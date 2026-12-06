<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\EstadoViaje;
use App\Enums\RolPersona;
use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Cuenta;
use App\Models\MedioPagoGuardado;
use App\Models\Persona;
use App\Models\Viaje;
use App\Notifications\CodigoRestablecimiento;
use App\Services\Pagos\MercadoPago\MediosDePagoGuardados;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;

/**
 * BK-01 / BK-14 (BACK-002 y BACK-003, 2026-12-01): recuperación y cambio de
 * contraseña, y edición de los datos de contacto propios.
 *
 * Recuperación con un código numérico de 6 dígitos (sirve igual en la app
 * móvil y en el panel, sin enlaces ni deep links). El código se guarda con
 * hash en `password_reset_tokens`, vence a los N minutos, es de un solo uso y
 * se invalida tras 5 intentos fallidos. Las respuestas no revelan si el email
 * existe.
 */
class CuentaPropiaController extends Controller
{
    private const INTENTOS_POR_CODIGO = 5;

    #[OA\Post(
        path: '/auth/password/olvide',
        summary: 'Pedir un código para restablecer la contraseña',
        description: 'Siempre responde 202 con el mismo mensaje, exista o no el email. Si existe, envía por correo un código de 6 dígitos.',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email'], properties: [new OA\Property(property: 'email', type: 'string', format: 'email')])),
        responses: [
            new OA\Response(response: 202, description: 'Pedido recibido.'),
            new OA\Response(response: 422, description: 'Email con formato inválido.'),
            new OA\Response(response: 429, description: 'Demasiados pedidos.'),
        ],
    )]
    public function olvide(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $email = mb_strtolower(trim($validated['email']));

        $clave = 'password-olvide:'.hash('sha256', $email);
        $maximo = max(1, (int) config('remiseria.abuso.restablecer_pedidos_por_hora'));
        if (RateLimiter::tooManyAttempts($clave, $maximo)) {
            return response()->json(
                ['message' => 'Demasiados pedidos. Intentá de nuevo más tarde.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) RateLimiter::availableIn($clave)],
            );
        }
        RateLimiter::hit($clave, 3600);

        $cuenta = Cuenta::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if ($cuenta !== null) {
            $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $cuenta->email],
                ['token' => Hash::make($codigo), 'created_at' => now()],
            );
            RateLimiter::clear($this->claveIntentos($cuenta->email));

            $cuenta->notify(new CodigoRestablecimiento($codigo, $this->vigenciaMinutos()));
        }

        return response()->json([
            'message' => 'Si el email está registrado, te enviamos un código para restablecer la contraseña.',
        ], Response::HTTP_ACCEPTED);
    }

    #[OA\Post(
        path: '/auth/password/restablecer',
        summary: 'Restablecer la contraseña con el código recibido',
        description: 'Cambia la contraseña y revoca todas las sesiones de la cuenta. Código inválido, vencido o ya usado → 422 genérico.',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email', 'codigo', 'password', 'password_confirmation'], properties: [
            new OA\Property(property: 'email', type: 'string', format: 'email'),
            new OA\Property(property: 'codigo', type: 'string', example: '123456'),
            new OA\Property(property: 'password', type: 'string', format: 'password'),
            new OA\Property(property: 'password_confirmation', type: 'string', format: 'password'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Contraseña restablecida.'),
            new OA\Response(response: 422, description: 'Código inválido o vencido, o contraseña inválida.'),
        ],
    )]
    public function restablecer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'codigo' => ['required', 'string', 'regex:/^\d{6}$/'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
        ]);

        $error = ValidationException::withMessages([
            'codigo' => ['El código es inválido o venció. Pedí uno nuevo.'],
        ]);

        $email = mb_strtolower(trim($validated['email']));
        $cuenta = Cuenta::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($cuenta === null) {
            // Mismo costo que una verificación real (no revela si existe).
            Hash::check($validated['codigo'], Hash::make('señuelo'));
            throw $error;
        }

        $claveIntentos = $this->claveIntentos($cuenta->email);
        $registro = DB::table('password_reset_tokens')->where('email', $cuenta->email)->first();

        $vigente = $registro !== null
            && $registro->created_at !== null
            && now()->diffInMinutes($registro->created_at, true) <= $this->vigenciaMinutos()
            && ! RateLimiter::tooManyAttempts($claveIntentos, self::INTENTOS_POR_CODIGO);

        if (! $vigente || ! Hash::check($validated['codigo'], (string) $registro->token)) {
            if ($registro !== null) {
                RateLimiter::hit($claveIntentos, 3600);
                if (RateLimiter::tooManyAttempts($claveIntentos, self::INTENTOS_POR_CODIGO)) {
                    DB::table('password_reset_tokens')->where('email', $cuenta->email)->delete();
                }
            }
            throw $error;
        }

        DB::transaction(function () use ($cuenta, $validated): void {
            // El cast 'hashed' guarda el hash; Cuenta::booted revoca los tokens.
            $cuenta->update(['password' => $validated['password']]);
            DB::table('password_reset_tokens')->where('email', $cuenta->email)->delete();
        });
        RateLimiter::clear($claveIntentos);
        RateLimiter::clear('login:'.hash('sha256', mb_strtolower(trim($cuenta->email))));

        return response()->json(['message' => 'Contraseña restablecida. Ya podés iniciar sesión.']);
    }

    #[OA\Put(
        path: '/auth/password',
        summary: 'Cambiar la propia contraseña',
        description: 'Requiere la contraseña actual. Revoca todas las sesiones y devuelve un token nuevo para el dispositivo actual.',
        tags: ['Auth'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['password_actual', 'password', 'password_confirmation'], properties: [
            new OA\Property(property: 'password_actual', type: 'string', format: 'password'),
            new OA\Property(property: 'password', type: 'string', format: 'password'),
            new OA\Property(property: 'password_confirmation', type: 'string', format: 'password'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Contraseña cambiada; data.token es el nuevo token.'),
            new OA\Response(response: 422, description: 'Contraseña actual incorrecta o nueva inválida.'),
            new OA\Response(response: 429, description: 'Demasiados intentos con la contraseña actual incorrecta.'),
        ],
    )]
    public function cambiarPassword(Request $request): JsonResponse
    {
        /** @var Cuenta $cuenta */
        $cuenta = $request->user();

        $validated = $request->validate([
            'password_actual' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::min(8), 'different:password_actual'],
        ]);

        $this->verificarPasswordActual($cuenta, $validated['password_actual']);

        $cuenta->update(['password' => $validated['password']]);

        return response()->json([
            'message' => 'Contraseña actualizada.',
            'data' => $this->tokenNuevo($cuenta),
        ]);
    }

    #[OA\Patch(
        path: '/auth/me',
        summary: 'Editar los datos de contacto propios',
        description: 'Solo teléfono y email (nunca rol, DNI ni nombre). Cambiar el email exige password_actual, revoca las sesiones y devuelve un token nuevo en data.token.',
        tags: ['Auth'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(properties: [
            new OA\Property(property: 'telefono', type: 'string', nullable: true),
            new OA\Property(property: 'email', type: 'string', format: 'email'),
            new OA\Property(property: 'password_actual', type: 'string', format: 'password'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Datos actualizados; data.cuenta con el perfil y data.token si cambió el email.'),
            new OA\Response(response: 422, description: 'Error de validación.'),
        ],
    )]
    public function actualizarDatos(Request $request): JsonResponse
    {
        /** @var Cuenta $cuenta */
        $cuenta = $request->user();

        $validated = $request->validate([
            'telefono' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\+?[\d\s\-()]{6,30}$/'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', 'unique:cuentas,email,'.$cuenta->id],
            'password_actual' => ['required_with:email', 'string'],
        ]);

        $cambiaEmail = array_key_exists('email', $validated)
            && mb_strtolower($validated['email']) !== mb_strtolower($cuenta->email);

        if ($cambiaEmail) {
            $this->verificarPasswordActual($cuenta, (string) $validated['password_actual']);
        }

        DB::transaction(function () use ($cuenta, $validated, $cambiaEmail): void {
            if (array_key_exists('telefono', $validated)) {
                $cuenta->persona()->update(['telefono' => $validated['telefono']]);
            }
            if ($cambiaEmail) {
                $cuenta->update(['email' => $validated['email']]);
            }
        });

        $cuenta->refresh()->unsetRelation('persona');

        $data = ['cuenta' => AuthController::perfil($cuenta)];
        if ($cambiaEmail) {
            $data += $this->tokenNuevo($cuenta);
        }

        return response()->json(['message' => 'Datos actualizados.', 'data' => $data]);
    }

    #[OA\Delete(
        path: '/auth/me',
        summary: 'Eliminar la propia cuenta (pasajeros)',
        description: 'Requisito de Google Play. Exige password_actual. Borra la cuenta de acceso, sus sesiones, dispositivos de push y cotizaciones, desvincula las tarjetas guardadas y anonimiza los datos personales (DNI, nombre, apellido y teléfono). Los viajes, pagos y comprobantes ya emitidos se conservan por obligación contable, asociados a un "Usuario eliminado". Los conductores y administradores no pueden eliminarse solos: los da de baja la central.',
        tags: ['Auth'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['password_actual'], properties: [
            new OA\Property(property: 'password_actual', type: 'string', format: 'password'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Cuenta eliminada; el token deja de valer.'),
            new OA\Response(response: 403, description: 'La cuenta no es de un pasajero.'),
            new OA\Response(response: 409, description: 'Tiene un viaje o una reserva activos (se devuelve su id en "viaje_activo_id").'),
            new OA\Response(response: 422, description: 'Contraseña actual faltante o incorrecta.'),
            new OA\Response(response: 429, description: 'Demasiados intentos con la contraseña actual incorrecta.'),
        ],
    )]
    public function eliminarCuenta(Request $request, MediosDePagoGuardados $medios): JsonResponse
    {
        /** @var Cuenta $cuenta */
        $cuenta = $request->user();

        if ($cuenta->rol !== RolPersona::Cliente) {
            return response()->json([
                'message' => 'Las cuentas de conductores y administradores las da de baja la central.',
            ], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate(['password_actual' => ['required', 'string']]);
        $this->verificarPasswordActual($cuenta, $validated['password_actual']);

        $viajeActivo = DB::transaction(function () use ($cuenta, $medios): ?int {
            // Bloquea al cliente: una solicitud de viaje simultánea espera a
            // que termine la baja (RegistroViajeService bloquea la misma fila).
            Cliente::query()->lockForUpdate()->find($cuenta->persona_id);

            $viajeActivo = Viaje::query()
                ->where('cliente_id', $cuenta->persona_id)
                ->whereIn('estado', [EstadoViaje::Reservado, EstadoViaje::Solicitado, EstadoViaje::Aceptado, EstadoViaje::EnCurso])
                ->orderByDesc('id')
                ->value('id');

            if ($viajeActivo !== null) {
                return (int) $viajeActivo;
            }

            // Las tarjetas se desvinculan también en Mercado Pago (job en cola
            // después del commit).
            MedioPagoGuardado::query()->activos()->where('cliente_id', $cuenta->persona_id)->get()
                ->each(fn (MedioPagoGuardado $medio) => $medios->desvincular($medio));

            // La persona se conserva (viajes, pagos y comprobantes la
            // referencian) pero sin datos que identifiquen a nadie. El DNI es
            // único: se reemplaza por un valor que no puede ser un DNI real.
            Persona::query()->whereKey($cuenta->persona_id)->update([
                'dni' => 'BAJA-'.$cuenta->persona_id,
                'nombre' => 'Usuario',
                'apellido' => 'eliminado',
                'telefono' => null,
            ]);

            DB::table('password_reset_tokens')->where('email', $cuenta->email)->delete();
            $cuenta->tokens()->delete();
            // dispositivos_push y cotizaciones se borran en cascada.
            $cuenta->delete();

            return null;
        });

        if ($viajeActivo !== null) {
            return response()->json([
                'message' => 'Tenés un viaje o una reserva activos. Cancelalos o esperá a que terminen para eliminar la cuenta.',
                'viaje_activo_id' => $viajeActivo,
            ], Response::HTTP_CONFLICT);
        }

        RateLimiter::clear('password-actual:'.$cuenta->id);

        return response()->json(['message' => 'Tu cuenta se eliminó.']);
    }

    private function verificarPasswordActual(Cuenta $cuenta, string $password): void
    {
        $clave = 'password-actual:'.$cuenta->id;

        if (RateLimiter::tooManyAttempts($clave, 5)) {
            throw ValidationException::withMessages([
                'password_actual' => ['Demasiados intentos. Esperá unos minutos.'],
            ])->status(Response::HTTP_TOO_MANY_REQUESTS);
        }

        if (! Hash::check($password, $cuenta->password)) {
            RateLimiter::hit($clave, 900);
            throw ValidationException::withMessages([
                'password_actual' => ['La contraseña actual es incorrecta.'],
            ]);
        }

        RateLimiter::clear($clave);
    }

    /**
     * @return array{token: string, token_type: string}
     */
    private function tokenNuevo(Cuenta $cuenta): array
    {
        $token = $cuenta->createToken(name: 'api-token', abilities: [$cuenta->rol->value]);

        return ['token' => $token->plainTextToken, 'token_type' => 'Bearer'];
    }

    private function claveIntentos(string $email): string
    {
        return 'password-codigo:'.hash('sha256', mb_strtolower(trim($email)));
    }

    private function vigenciaMinutos(): int
    {
        return max(5, (int) config('remiseria.abuso.restablecer_vigencia_minutos'));
    }
}
