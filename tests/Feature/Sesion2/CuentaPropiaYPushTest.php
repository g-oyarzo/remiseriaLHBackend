<?php

declare(strict_types=1);

namespace Tests\Feature\Sesion2;

use App\Enums\EstadoViaje;
use App\Enums\RolPersona;
use App\Events\AsignacionOfrecida;
use App\Events\ViajeCambioEstado;
use App\Listeners\EnviarPushDeEstadoAlPasajero;
use App\Listeners\EnviarPushDeOferta;
use App\Models\AsignacionViaje;
use App\Models\Cliente;
use App\Models\Conductor;
use App\Models\Cuenta;
use App\Models\DispositivoPush;
use App\Models\Viaje;
use App\Notifications\CodigoRestablecimiento;
use App\Services\Push\ExpoPushProveedor;
use App\Services\Push\ProveedorPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PedidoHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Sesión 2 (2026-12-01): BACK-001 (push), BACK-002 (recuperación de
 * contraseña) y BACK-003 (cambio de contraseña y datos propios).
 */
class CuentaPropiaYPushTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN_A = 'ExponentPushToken[aaaaaaaaaaaaaaaaaaaaaa]';

    private const TOKEN_B = 'ExponentPushToken[bbbbbbbbbbbbbbbbbbbbbb]';

    private function cliente(string $password = 'clave-vieja-1'): Cuenta
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Cliente, 'password' => Hash::make($password)]);
        Cliente::factory()->create(['persona_id' => $cuenta->persona_id]);

        return $cuenta;
    }

    private function conductor(): Cuenta
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Conductor]);
        Conductor::factory()->create(['persona_id' => $cuenta->persona_id]);

        return $cuenta;
    }

    // ------------------------------------------------------- BACK-002

    public function test_back002_olvide_responde_igual_exista_o_no_el_email(): void
    {
        Notification::fake();
        $cuenta = $this->cliente();

        $existe = $this->postJson('/api/v1/auth/password/olvide', ['email' => $cuenta->email])->assertStatus(202)->json();
        $noExiste = $this->postJson('/api/v1/auth/password/olvide', ['email' => 'nadie@example.com'])->assertStatus(202)->json();

        $this->assertSame($existe, $noExiste);
        Notification::assertSentTo($cuenta, CodigoRestablecimiento::class);
        Notification::assertSentTimes(CodigoRestablecimiento::class, 1);
        $this->assertDatabaseCount('password_reset_tokens', 1);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'nadie@example.com']);
    }

    public function test_back002_restablecer_con_el_codigo_cambia_la_clave_y_revoca_sesiones(): void
    {
        Notification::fake();
        $cuenta = $this->cliente();
        $tokenViejo = $cuenta->createToken('api-token')->plainTextToken;

        $this->postJson('/api/v1/auth/password/olvide', ['email' => $cuenta->email])->assertStatus(202);

        $codigo = null;
        Notification::assertSentTo($cuenta, CodigoRestablecimiento::class, function (CodigoRestablecimiento $n) use (&$codigo): bool {
            $codigo = $n->codigo;

            return (bool) preg_match('/^\d{6}$/', $n->codigo);
        });

        // Código equivocado → 422 genérico.
        $incorrecto = $codigo === '000000' ? '111111' : '000000';
        $this->postJson('/api/v1/auth/password/restablecer', [
            'email' => $cuenta->email, 'codigo' => $incorrecto, 'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
        ])->assertUnprocessable()->assertJsonValidationErrors('codigo');

        $this->postJson('/api/v1/auth/password/restablecer', [
            'email' => $cuenta->email, 'codigo' => $codigo, 'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
        ])->assertOk();

        $this->assertTrue(Hash::check('clave-nueva-1', $cuenta->fresh()->password));
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenViejo)->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Un solo uso.
        $this->postJson('/api/v1/auth/password/restablecer', [
            'email' => $cuenta->email, 'codigo' => $codigo, 'password' => 'otra-clave-1', 'password_confirmation' => 'otra-clave-1',
        ])->assertUnprocessable();
    }

    public function test_back002_el_codigo_se_invalida_tras_cinco_intentos_y_vence(): void
    {
        Notification::fake();
        $cuenta = $this->cliente();
        $this->postJson('/api/v1/auth/password/olvide', ['email' => $cuenta->email]);

        $codigo = null;
        Notification::assertSentTo($cuenta, CodigoRestablecimiento::class, function ($n) use (&$codigo): bool {
            $codigo = $n->codigo;

            return true;
        });
        $incorrecto = $codigo === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $intento) {
            $this->postJson('/api/v1/auth/password/restablecer', [
                'email' => $cuenta->email, 'codigo' => $incorrecto, 'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
            ])->assertUnprocessable();
        }

        // Ni siquiera el correcto sirve después de 5 fallos.
        $this->postJson('/api/v1/auth/password/restablecer', [
            'email' => $cuenta->email, 'codigo' => $codigo, 'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
        ])->assertUnprocessable();
        $this->assertTrue(Hash::check('clave-vieja-1', $cuenta->fresh()->password));

        // Vencimiento: código nuevo con fecha vieja.
        $this->postJson('/api/v1/auth/password/olvide', ['email' => $cuenta->email]);
        DB::table('password_reset_tokens')->update(['token' => Hash::make('123456'), 'created_at' => now()->subHours(2)]);
        $this->postJson('/api/v1/auth/password/restablecer', [
            'email' => $cuenta->email, 'codigo' => '123456', 'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
        ])->assertUnprocessable();
    }

    public function test_back002_limite_de_pedidos_por_email(): void
    {
        Notification::fake();
        $cuenta = $this->cliente();

        foreach (range(1, 3) as $i) {
            $this->postJson('/api/v1/auth/password/olvide', ['email' => $cuenta->email])->assertStatus(202);
        }
        $this->postJson('/api/v1/auth/password/olvide', ['email' => $cuenta->email])
            ->assertStatus(429)->assertHeader('Retry-After');
    }

    // ------------------------------------------------------- BACK-003

    public function test_back003_cambiar_password_devuelve_token_nuevo_y_revoca_el_anterior(): void
    {
        $cuenta = $this->cliente();
        $viejo = $cuenta->createToken('api-token', ['cliente'])->plainTextToken;

        $this->withToken($viejo)->putJson('/api/v1/auth/password', [
            'password_actual' => 'incorrecta', 'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
        ])->assertUnprocessable()->assertJsonValidationErrors('password_actual');

        $nuevo = $this->withToken($viejo)->putJson('/api/v1/auth/password', [
            'password_actual' => 'clave-vieja-1', 'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
        ])->assertOk()->json('data.token');

        $this->assertNotEmpty($nuevo);
        $this->assertTrue(Hash::check('clave-nueva-1', $cuenta->fresh()->password));
        $this->app['auth']->forgetGuards();
        $this->withToken($viejo)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($nuevo)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_back003_patch_me_solo_telefono_y_email_con_clave(): void
    {
        $cuenta = $this->cliente();
        $dniOriginal = $cuenta->persona->dni;

        $this->actingAs($cuenta)->patchJson('/api/v1/auth/me', [
            'telefono' => '221 444-5555', 'rol' => 'administrador', 'dni' => '99999999', 'nombre' => 'Hacker',
        ])->assertOk()->assertJsonPath('data.cuenta.persona.telefono', '221 444-5555')->assertJsonMissingPath('data.token');

        $cuenta->refresh();
        $this->assertSame(RolPersona::Cliente, $cuenta->rol);
        $this->assertSame($dniOriginal, $cuenta->persona->dni);

        $this->actingAs($cuenta)->patchJson('/api/v1/auth/me', ['email' => 'nuevo@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('password_actual');

        $this->actingAs($cuenta)->patchJson('/api/v1/auth/me', ['email' => 'nuevo@example.com', 'password_actual' => 'clave-vieja-1'])
            ->assertOk()->assertJsonPath('data.cuenta.email', 'nuevo@example.com')->assertJsonStructure(['data' => ['token']]);

        $otro = $this->cliente();
        $this->actingAs($otro)->patchJson('/api/v1/auth/me', ['email' => 'nuevo@example.com', 'password_actual' => 'clave-vieja-1'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    // ------------------------------------------------------- BACK-001

    public function test_back001_registrar_y_borrar_dispositivo(): void
    {
        $a = $this->cliente();
        $b = $this->cliente();

        $this->actingAs($a)->postJson('/api/v1/dispositivos', ['token' => self::TOKEN_A, 'plataforma' => 'android'])->assertCreated();
        $this->actingAs($a)->postJson('/api/v1/dispositivos', ['token' => self::TOKEN_A, 'plataforma' => 'android'])->assertOk();
        $this->actingAs($a)->postJson('/api/v1/dispositivos', ['token' => 'cualquier-cosa', 'plataforma' => 'android'])->assertUnprocessable();
        $this->assertDatabaseCount('dispositivos_push', 1);

        // B no puede borrar el token de A.
        $this->actingAs($b)->deleteJson('/api/v1/dispositivos', ['token' => self::TOKEN_A])->assertOk();
        $this->assertDatabaseHas('dispositivos_push', ['token' => self::TOKEN_A, 'cuenta_id' => $a->id]);

        // El teléfono cambia de usuario: el token pasa a B.
        $this->actingAs($b)->postJson('/api/v1/dispositivos', ['token' => self::TOKEN_A, 'plataforma' => 'android'])->assertOk();
        $this->assertDatabaseHas('dispositivos_push', ['token' => self::TOKEN_A, 'cuenta_id' => $b->id]);

        $this->actingAs($b)->deleteJson('/api/v1/dispositivos', ['token' => self::TOKEN_A])->assertOk();
        $this->assertDatabaseCount('dispositivos_push', 0);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/dispositivos', ['token' => self::TOKEN_B, 'plataforma' => 'ios'])->assertUnauthorized();
    }

    public function test_back001_logout_y_cambio_de_clave_borran_los_dispositivos(): void
    {
        $cuenta = $this->cliente();
        $token = $cuenta->createToken('api-token', ['cliente'])->plainTextToken;
        DispositivoPush::query()->create(['cuenta_id' => $cuenta->id, 'plataforma' => 'android', 'token' => self::TOKEN_A]);

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseCount('dispositivos_push', 0);

        DispositivoPush::query()->create(['cuenta_id' => $cuenta->id, 'plataforma' => 'android', 'token' => self::TOKEN_B]);
        $cuenta->update(['password' => 'otra-clave-123']);
        $this->assertDatabaseCount('dispositivos_push', 0);
    }

    public function test_back001_oferta_envia_push_sin_direcciones_y_marca_tokens_invalidos(): void
    {
        config(['services.push.driver' => 'expo', 'services.push.expo.url' => 'https://exp.host.test/push']);
        $this->app->forgetInstance(ProveedorPush::class);

        Http::fake(['exp.host.test/*' => Http::response(['data' => [
            ['status' => 'ok', 'id' => 'x'],
            ['status' => 'error', 'message' => 'no', 'details' => ['error' => 'DeviceNotRegistered']],
        ]])]);

        $chofer = $this->conductor();
        DispositivoPush::query()->create(['cuenta_id' => $chofer->id, 'plataforma' => 'android', 'token' => self::TOKEN_A]);
        DispositivoPush::query()->create(['cuenta_id' => $chofer->id, 'plataforma' => 'android', 'token' => self::TOKEN_B]);

        $viaje = Viaje::factory()->create(['origen_calle' => 'Calle 7', 'origen_numero' => '1234']);
        $asignacion = AsignacionViaje::query()->create([
            'viaje_id' => $viaje->id,
            'conductor_id' => $chofer->persona_id,
            'estado' => 'pendiente',
            'expira_en' => now()->addSeconds(30),
            'distancia_metros' => 500,
            'intento' => 1,
            'puntaje' => 1.0,
        ]);

        app(EnviarPushDeOferta::class)->handle(new AsignacionOfrecida($asignacion->fresh()));

        Http::assertSent(function (PedidoHttp $pedido) use ($asignacion, $viaje): bool {
            $mensajes = $pedido->data();
            $this->assertCount(2, $mensajes);
            $this->assertSame([
                'tipo' => 'asignacion.ofrecida',
                'asignacion_id' => $asignacion->id,
                'viaje_id' => $viaje->id,
                'expira_en' => $asignacion->fresh()->expira_en->toIso8601String(),
            ], $mensajes[0]['data']);
            $this->assertStringNotContainsString('Calle 7', json_encode($mensajes));
            $this->assertSame('high', $mensajes[0]['priority']);

            return true;
        });

        $this->assertNull(DispositivoPush::query()->where('token', self::TOKEN_A)->value('invalidado_en'));
        $this->assertNotNull(DispositivoPush::query()->where('token', self::TOKEN_B)->value('invalidado_en'));
    }

    public function test_back001_cambio_de_estado_avisa_al_pasajero_y_el_driver_null_no_envia(): void
    {
        config(['services.push.driver' => 'expo', 'services.push.expo.url' => 'https://exp.host.test/push']);
        $this->app->forgetInstance(ProveedorPush::class);
        Http::fake(['exp.host.test/*' => Http::response(['data' => [['status' => 'ok']]])]);

        $pasajero = $this->cliente();
        DispositivoPush::query()->create(['cuenta_id' => $pasajero->id, 'plataforma' => 'ios', 'token' => self::TOKEN_A]);
        $viaje = Viaje::factory()->create(['cliente_id' => $pasajero->persona_id]);

        app(EnviarPushDeEstadoAlPasajero::class)->handle(new ViajeCambioEstado($viaje->id, EstadoViaje::Aceptado));
        Http::assertSentCount(1);

        // Estados sin aviso: no se envía.
        app(EnviarPushDeEstadoAlPasajero::class)->handle(new ViajeCambioEstado($viaje->id, EstadoViaje::Solicitado));
        Http::assertSentCount(1);

        // Con el driver por defecto (null) no sale ningún pedido.
        config(['services.push.driver' => 'null']);
        $this->app->forgetInstance(ProveedorPush::class);
        app(EnviarPushDeEstadoAlPasajero::class)->handle(new ViajeCambioEstado($viaje->id, EstadoViaje::Finalizado));
        Http::assertSentCount(1);

        $this->assertInstanceOf(ExpoPushProveedor::class, (function () {
            config(['services.push.driver' => 'expo']);

            return app(ProveedorPush::class);
        })());
    }
}
