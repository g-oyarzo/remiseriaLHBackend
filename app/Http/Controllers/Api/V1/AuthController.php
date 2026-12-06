<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\EstadoConductor;
use App\Enums\RolPersona;
use App\Http\Controllers\Controller;
use App\Models\Administrador;
use App\Models\Cliente;
use App\Models\Conductor;
use App\Models\Cuenta;
use App\Models\DispositivoPush;
use App\Models\Persona;
use App\OpenApi\Schemas\AuthTokenResponse as AuthTokenResponseSchema;
use App\OpenApi\Schemas\ErrorResponse;
use App\OpenApi\Schemas\LoginRequest as LoginRequestSchema;
use App\OpenApi\Schemas\MeResponse as MeResponseSchema;
use App\OpenApi\Schemas\RefreshTokenResponse as RefreshTokenResponseSchema;
use App\OpenApi\Schemas\RegisterRequest as RegisterRequestSchema;
use App\OpenApi\Schemas\ServerErrorResponse;
use App\OpenApi\Schemas\SimpleMessageResponse;
use App\OpenApi\Schemas\ValidationErrorResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    /**
     * POST /api/v1/auth/login
     *
     * Autentica al usuario y devuelve un token Bearer (Sanctum).
     */
    #[OA\Post(
        path: '/auth/login',
        summary: 'Iniciar sesión',
        description: 'Autentica por email/contraseña. Revoca cualquier token previo de la cuenta (se admite una sola sesión activa a la vez) y emite uno nuevo.',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: LoginRequestSchema::class),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Login exitoso.', content: new OA\JsonContent(ref: AuthTokenResponseSchema::class)),
            new OA\Response(response: 401, description: 'Credenciales inválidas.', content: new OA\JsonContent(ref: ErrorResponse::class)),
            new OA\Response(response: 422, description: 'Error de validación.', content: new OA\JsonContent(ref: ValidationErrorResponse::class)),
            new OA\Response(response: 500, description: 'Error interno del servidor.', content: new OA\JsonContent(ref: ServerErrorResponse::class)),
        ],
    )]
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Seguridad (SEC-05): límite de intentos fallidos por cuenta, además
        // del límite por IP de la ruta (que no frena un ataque distribuido).
        // Se aplica igual exista o no el email, para no permitir enumerarlo.
        $claveIntentos = 'login:'.hash('sha256', mb_strtolower(trim($validated['email'])));
        $maxIntentos = max(1, (int) config('remiseria.abuso.login_intentos_por_cuenta'));

        if (RateLimiter::tooManyAttempts($claveIntentos, $maxIntentos)) {
            return response()->json([
                'message' => 'Demasiados intentos fallidos. Intentá de nuevo más tarde.',
            ], Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) RateLimiter::availableIn($claveIntentos)]);
        }

        $cuenta = Cuenta::query()
            ->where('email', $validated['email'])
            ->first();

        // Corrección de auditoría (HALL-014, parte 2): antes, si el email no
        // existía, se retornaba de inmediato sin llamar a Hash::check(). El
        // hasheo de contraseñas (bcrypt) es intencionalmente costoso en CPU,
        // así que un email inexistente respondía notablemente más rápido que
        // uno existente con contraseña incorrecta. Ese delta de tiempo es un
        // canal lateral clásico para enumerar qué emails están registrados,
        // incluso sin que el mensaje de error lo diga explícitamente. Ahora
        // siempre se ejecuta un Hash::check() (contra un hash "señuelo" si
        // la cuenta no existe) para que ambos casos tomen un tiempo similar.
        //
        // SEC-18 (2026-11-21): el Hash::check() se evalúa SIEMPRE, antes del
        // if. Con `! $cuenta || ! Hash::check(...)` el `||` cortocircuitaba y
        // con un email inexistente nunca se verificaba nada: la paridad de
        // tiempos dependía de que Hash::make() del señuelo costara lo mismo.
        $hashParaComparar = $cuenta?->password ?? self::hashSeñuelo();
        $coincide = Hash::check($validated['password'], $hashParaComparar);

        if (! $cuenta || ! $coincide) {
            RateLimiter::hit($claveIntentos, max(60, (int) config('remiseria.abuso.login_bloqueo_segundos')));

            return response()->json([
                'message' => 'Credenciales inválidas.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // Un conductor dado de baja (CU 13) no debe poder volver a obtener un
        // token: la baja lógica conserva su cuenta solo por historial.
        if ($cuenta->rol === RolPersona::Conductor
            && Conductor::query()->whereKey($cuenta->persona_id)->value('estado') === EstadoConductor::Eliminado) {
            return response()->json([
                'message' => 'La cuenta se encuentra deshabilitada.',
            ], Response::HTTP_FORBIDDEN);
        }

        RateLimiter::clear($claveIntentos);

        // Revocar tokens anteriores para evitar acumulación (1 sesión activa).
        $cuenta->tokens()->delete();

        $token = $cuenta->createToken(
            name: 'api-token',
            abilities: [$cuenta->rol->value],
        );

        return response()->json([
            'message' => 'Inicio de sesión exitoso.',
            'data' => [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                // BK-08 (2026-12-01, aditivo): mismas claves que antes
                // (id, email, rol, persona) + el subtipo como en /auth/me.
                'cuenta' => self::perfil($cuenta),
            ],
        ]);
    }

    /**
     * Hash bcrypt fijo usado únicamente para equiparar el tiempo de
     * respuesta de login() cuando el email no existe (ver HALL-014). Nunca
     * puede coincidir con ninguna contraseña real: no corresponde a ningún
     * texto plano conocido, solo se usa como entrada dummy de Hash::check().
     */
    private static function hashSeñuelo(): string
    {
        // Seguridad (SEC-18, 2026-11-21): antes era una variable `static`,
        // que en PHP-FPM se reinicia en cada pedido, así que cada login con un
        // email inexistente pagaba un Hash::make() completo. Ahora el señuelo
        // se calcula una vez y queda en la caché (string, no objeto), y login()
        // lo verifica con Hash::check() igual que un hash real: los dos casos
        // cuestan exactamente un bcrypt. La clave incluye una huella
        // de la configuración de hashing (algoritmo y costo) para que el
        // señuelo cueste siempre lo mismo que un hash real.
        $huella = hash('xxh128', (string) json_encode(config('hashing')));

        return Cache::rememberForever(
            "auth:hash-senuelo:{$huella}",
            fn (): string => Hash::make(Str::random(32)),
        );
    }

    /**
     * POST /api/v1/auth/register
     *
     * Registra un nuevo cliente (único rol auto-registrable).
     */
    #[OA\Post(
        path: '/auth/register',
        summary: 'Registrar un nuevo cliente',
        description: 'Único rol auto-registrable. Crea Persona + Cliente + Cuenta en una transacción y devuelve un token Bearer.',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: RegisterRequestSchema::class),
        ),
        responses: [
            new OA\Response(response: 201, description: 'Cuenta creada.', content: new OA\JsonContent(ref: AuthTokenResponseSchema::class)),
            new OA\Response(response: 422, description: 'Error de validación (formato inválido, contraseñas no coinciden, o DNI/email ya registrados — mensaje genérico por diseño, ver HALL-014).', content: new OA\JsonContent(ref: ValidationErrorResponse::class)),
        ],
    )]
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'dni' => ['required', 'string', 'max:15'],
            'nombre' => ['required', 'string', 'max:100'],
            'apellido' => ['required', 'string', 'max:100'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        // Corrección de auditoría (HALL-014): antes se usaban las reglas
        // unique:personas,dni y unique:cuentas,email directamente en
        // validate(). Laravel genera un mensaje de error distinto para cada
        // una ("El dni ya ha sido registrado." vs "El email ya ha sido
        // registrado."), lo que permite a un atacante enumerar qué DNIs y
        // emails ya existen en el sistema probando registros uno por uno y
        // mirando cuál de los dos campos falla.
        //
        // Ahora se comprueba la existencia de ambos por separado, pero se
        // devuelve el mismo mensaje genérico en ambos campos sin importar
        // cuál (o cuáles) de los dos ya estaba en uso, de forma que la
        // respuesta sea indistinguible entre "el dni ya existe", "el email
        // ya existe" y "ambos ya existen".
        $dniExiste = Persona::query()->where('dni', $validated['dni'])->exists();
        $emailExiste = Cuenta::query()->where('email', $validated['email'])->exists();

        if ($dniExiste || $emailExiste) {
            throw ValidationException::withMessages([
                'dni' => ['No fue posible completar el registro con los datos ingresados.'],
                'email' => ['No fue posible completar el registro con los datos ingresados.'],
            ]);
        }

        try {
            $cuenta = DB::transaction(function () use ($validated): Cuenta {
                $persona = Persona::query()->create([
                    'dni' => $validated['dni'],
                    'nombre' => $validated['nombre'],
                    'apellido' => $validated['apellido'],
                    'telefono' => $validated['telefono'] ?? null,
                ]);

                Cliente::query()->create(['persona_id' => $persona->id]);

                return Cuenta::query()->create([
                    'persona_id' => $persona->id,
                    'email' => $validated['email'],
                    'password' => $validated['password'], // cast 'hashed' en el modelo
                    'rol' => RolPersona::Cliente,
                ]);
            });
        } catch (QueryException $e) {
            // Red de seguridad ante una colisión genuina de concurrencia
            // (dos registros con el mismo dni/email casi simultáneos): los
            // unique() de BD la detectan igual, y acá se traduce a la misma
            // respuesta 422 genérica en lugar de un 500 sin controlar.
            if ($e->getCode() === '23000') {
                throw ValidationException::withMessages([
                    'dni' => ['No fue posible completar el registro con los datos ingresados.'],
                    'email' => ['No fue posible completar el registro con los datos ingresados.'],
                ]);
            }

            throw $e;
        }

        $token = $cuenta->createToken(
            name: 'api-token',
            abilities: [RolPersona::Cliente->value],
        );

        return response()->json([
            'message' => 'Registro exitoso.',
            'data' => [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
                'cuenta' => [
                    'id' => $cuenta->id,
                    'email' => $cuenta->email,
                    'rol' => $cuenta->rol->value,
                    'persona' => $cuenta->persona,
                ],
            ],
        ], Response::HTTP_CREATED);
    }

    /**
     * POST /api/v1/auth/logout
     *
     * Revoca el token actual.
     */
    #[OA\Post(
        path: '/auth/logout',
        summary: 'Cerrar sesión',
        description: 'Revoca únicamente el token Bearer usado en esta request (currentAccessToken).',
        tags: ['Auth'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Sesión cerrada.', content: new OA\JsonContent(ref: SimpleMessageResponse::class)),
            new OA\Response(response: 401, description: 'No autenticado.', content: new OA\JsonContent(ref: ErrorResponse::class)),
        ],
    )]
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        // BACK-001 (2026-12-01): con la sesión cerrada, el teléfono no debe
        // seguir recibiendo ofertas ni avisos de esta cuenta.
        DispositivoPush::query()->where('cuenta_id', $request->user()->id)->delete();

        return response()->json([
            'message' => 'Sesión cerrada correctamente.',
        ]);
    }

    /**
     * GET /api/v1/auth/me
     *
     * Devuelve la información del usuario autenticado.
     */
    #[OA\Get(
        path: '/auth/me',
        summary: 'Usuario autenticado',
        description: 'Devuelve la cuenta autenticada junto con su subtipo (cliente/conductor/administrador) según el rol.',
        tags: ['Auth'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'OK.', content: new OA\JsonContent(ref: MeResponseSchema::class)),
            new OA\Response(response: 401, description: 'No autenticado.', content: new OA\JsonContent(ref: ErrorResponse::class)),
        ],
    )]
    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => self::perfil($request->user())]);
    }

    /**
     * Cuenta + persona + subtipo según el rol. Lo usan /auth/me y, desde la
     * sesión 2 (BK-08, aditivo), las respuestas de login y registro.
     * BK-13 / BACK-012 (2026-12-01): el vehículo del conductor incluye la marca.
     *
     * @return array<string, mixed>
     */
    public static function perfil(Cuenta $cuenta): array
    {
        $cuenta->loadMissing('persona');

        $data = [
            'id' => $cuenta->id,
            'email' => $cuenta->email,
            'rol' => $cuenta->rol->value,
            'persona' => $cuenta->persona,
        ];

        match ($cuenta->rol) {
            RolPersona::Cliente => $data['cliente'] = Cliente::query()->find($cuenta->persona_id),
            RolPersona::Conductor => $data['conductor'] = Conductor::query()
                ->with('vehiculo.marca')
                ->find($cuenta->persona_id),
            RolPersona::Administrador => $data['administrador'] = Administrador::query()->find($cuenta->persona_id),
        };

        return $data;
    }

    /**
     * POST /api/v1/auth/refresh-token
     *
     * Revoca el token actual y emite uno nuevo (rotación de token).
     */
    #[OA\Post(
        path: '/auth/refresh-token',
        summary: 'Rotar token',
        description: 'Revoca el token Bearer actual y emite uno nuevo con las mismas abilities (rol).',
        tags: ['Auth'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Token renovado.', content: new OA\JsonContent(ref: RefreshTokenResponseSchema::class)),
            new OA\Response(response: 401, description: 'No autenticado.', content: new OA\JsonContent(ref: ErrorResponse::class)),
        ],
    )]
    public function refreshToken(Request $request): JsonResponse
    {
        $cuenta = $request->user();

        // Revocar token actual.
        $cuenta->currentAccessToken()->delete();

        $token = $cuenta->createToken(
            name: 'api-token',
            abilities: [$cuenta->rol->value],
        );

        return response()->json([
            'message' => 'Token renovado exitosamente.',
            'data' => [
                'token' => $token->plainTextToken,
                'token_type' => 'Bearer',
            ],
        ]);
    }
}
