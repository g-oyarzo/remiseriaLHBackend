<?php

declare(strict_types=1);

namespace Tests\Feature\Revision;

use App\Enums\EstadoViaje;
use App\Enums\RolPersona;
use App\Events\BusquedaDeConductorAgotada;
use App\Events\ViajeListoParaDespacho;
use App\Jobs\AsignarConductorJob;
use App\Jobs\DesvincularMedioDePagoRemotoJob;
use App\Listeners\EnviarPushDeBusquedaAgotada;
use App\Models\Cliente;
use App\Models\Conductor;
use App\Models\Cuenta;
use App\Models\DispositivoPush;
use App\Models\MedioPagoGuardado;
use App\Models\Persona;
use App\Models\Tarifa;
use App\Models\Viaje;
use App\Notifications\CodigoRestablecimiento;
use App\Services\Asignacion\AsignadorConductores;
use App\Services\Mapas\ProveedorDistancia;
use App\Services\Mapas\Ruta;
use App\Services\Push\ProveedorPush;
use App\ValueObjects\Coordinate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PedidoHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Revisión 2026-12-04: pendientes del backend detectados al probar la app en
 * el emulador (SEGUIMIENTO_APP_PRODUCCION/GUIA_PUBLICACION.md §9).
 *
 * 1. Baja de la propia cuenta (DELETE /auth/me, requisito de Google Play).
 * 2. Búsqueda de conductor agotada: aviso al pasajero (canal del viaje y
 *    push) y sin cadenas de reintento duplicadas por el supervisor.
 * 3. El backend rechaza un segundo viaje inmediato del mismo pasajero.
 * 4. Correo de recuperación en español.
 */
class ArreglosPruebasAppTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'Clave-de-prueba-2026';

    private const TOKEN_PUSH = 'ExponentPushToken[aaaaaaaaaaaaaaaaaaaaaa]';

    /** @var array<string, mixed> */
    private array $pedido = [
        'origen_lat' => -34.9214,
        'origen_lng' => -57.9544,
        'destino_lat' => -34.9055,
        'destino_lng' => -57.9325,
        'metodo_pago' => 'efectivo',
    ];

    private int $consultasAlMapa = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Tarifa::factory()->create(['precio_base' => 1500, 'precio_por_km' => 350]);

        $consultas = &$this->consultasAlMapa;
        $this->app->instance(ProveedorDistancia::class, new class($consultas) implements ProveedorDistancia
        {
            public function __construct(private int &$consultas) {}

            public function calcularRuta(Coordinate $origen, Coordinate $destino): Ruta
            {
                $this->consultas++;

                return new Ruta(3000, 420, 'fake');
            }
        });
    }

    private function cliente(): Cuenta
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Cliente, 'password' => Hash::make(self::CLAVE)]);
        Cliente::factory()->create(['persona_id' => $cuenta->persona_id]);

        return $cuenta;
    }

    private function viajeDe(Cuenta $cliente, EstadoViaje $estado): Viaje
    {
        return Viaje::factory()->create(['cliente_id' => $cliente->persona_id, 'estado' => $estado]);
    }

    // ------------------------------------------------ 3. viaje duplicado

    public function test_no_se_puede_pedir_un_segundo_viaje_con_otro_activo(): void
    {
        Event::fake([ViajeListoParaDespacho::class]);

        foreach ([EstadoViaje::Solicitado, EstadoViaje::Aceptado, EstadoViaje::EnCurso] as $estado) {
            $cliente = $this->cliente();
            $activo = $this->viajeDe($cliente, $estado);
            $this->consultasAlMapa = 0;

            $this->actingAs($cliente)->postJson('/api/v1/cliente/viajes/solicitar', $this->pedido)
                ->assertConflict()
                ->assertJsonPath('viaje_activo_id', $activo->id)
                ->assertJsonPath('message', 'Ya tenés un viaje en curso. Cancelalo o esperá a que termine para pedir otro.');

            $this->assertSame(1, Viaje::query()->where('cliente_id', $cliente->persona_id)->count(), $estado->value);
            // Se rechaza antes de consultar (y gastar cuota de) el mapa.
            $this->assertSame(0, $this->consultasAlMapa, $estado->value);
        }

        // El endpoint anterior (POST /cliente/viajes) pasa por el mismo control.
        $this->actingAs($cliente)->postJson('/api/v1/cliente/viajes', $this->pedido)->assertConflict();

        Event::assertNotDispatched(ViajeListoParaDespacho::class);
    }

    public function test_reservas_viajes_terminados_y_viajes_ajenos_no_bloquean(): void
    {
        Event::fake([ViajeListoParaDespacho::class]);
        Queue::fake();
        $cliente = $this->cliente();
        $this->viajeDe($cliente, EstadoViaje::Reservado);
        $this->viajeDe($cliente, EstadoViaje::Finalizado);
        $this->viajeDe($cliente, EstadoViaje::Cancelado);
        $this->viajeDe($this->cliente(), EstadoViaje::Solicitado);

        $this->actingAs($cliente)->postJson('/api/v1/cliente/viajes/solicitar', $this->pedido)->assertCreated();

        // Con un viaje activo se puede seguir reservando para más adelante.
        $this->actingAs($cliente)->postJson('/api/v1/cliente/viajes/reservar', $this->pedido + [
            'fecha_viaje' => now()->addDay()->toIso8601String(),
        ])->assertCreated();
    }

    public function test_la_central_puede_cargar_un_segundo_viaje_por_telefono(): void
    {
        Event::fake([ViajeListoParaDespacho::class]);
        $cliente = $this->cliente();
        $this->viajeDe($cliente, EstadoViaje::Solicitado);
        $admin = Cuenta::factory()->create(['rol' => RolPersona::Administrador]);

        $this->actingAs($admin)->postJson('/api/v1/admin/viajes/registrar', $this->pedido + [
            'cliente_id' => $cliente->persona_id,
        ])->assertCreated();
    }

    // ------------------------------------- 2. búsqueda de conductor agotada

    public function test_vence_la_unica_oferta_y_el_pasajero_se_entera(): void
    {
        Event::fake([BusquedaDeConductorAgotada::class]);
        config([
            'remiseria.asignacion.max_reintentos_sin_candidatos' => 2,
            'remiseria.asignacion.tiempo_aceptacion_segundos' => 30,
        ]);
        $origen = new Coordinate(lat: -34.9214, lng: -57.9544);
        $chofer = Cuenta::factory()->create(['rol' => RolPersona::Conductor]);
        Conductor::factory()->disponibleEn($origen)->create(['persona_id' => $chofer->persona_id, 'calificacion' => 4.5]);
        $viaje = Viaje::factory()->create([
            'cliente_id' => $this->cliente()->persona_id,
            'estado' => EstadoViaje::Solicitado,
            'origen' => $origen,
            'despachado_en' => now(),
        ]);

        $asignador = app(AsignadorConductores::class);
        $asignador->buscarYOfrecer($viaje->id);
        $oferta = $viaje->asignaciones()->sole();

        // El único conductor no responde: la oferta vence, no se le vuelve a
        // ofrecer y, tras los reintentos sin candidatos, la búsqueda se agota.
        $this->travel(31)->seconds();
        $asignador->expirar($oferta->id);

        $this->assertSame(1, $viaje->asignaciones()->count());
        $this->assertNotNull($viaje->fresh()->busqueda_agotada_en);
        $this->assertSame(EstadoViaje::Solicitado, $viaje->fresh()->estado);
        Event::assertDispatched(BusquedaDeConductorAgotada::class, function (BusquedaDeConductorAgotada $e) use ($viaje): bool {
            $canales = array_map(fn ($canal) => $canal->name, $e->broadcastOn());

            return $canales === ['private-admin.despacho', "private-viaje.{$viaje->id}"];
        });

        // La API devuelve el dato que la app usa para mostrar el aviso.
        $this->actingAs(Cuenta::query()->where('persona_id', $viaje->cliente_id)->sole())
            ->getJson("/api/v1/viajes/{$viaje->id}")
            ->assertOk()
            ->assertJsonPath('data.busqueda_agotada_en', fn ($valor) => $valor !== null);
    }

    public function test_push_al_pasajero_cuando_se_agota_la_busqueda(): void
    {
        config(['services.push.driver' => 'expo', 'services.push.expo.url' => 'https://exp.host.test/push']);
        $this->app->forgetInstance(ProveedorPush::class);
        Http::fake(['exp.host.test/*' => Http::response(['data' => [['status' => 'ok']]])]);

        $pasajero = $this->cliente();
        DispositivoPush::query()->create(['cuenta_id' => $pasajero->id, 'plataforma' => 'android', 'token' => self::TOKEN_PUSH]);
        $viaje = $this->viajeDe($pasajero, EstadoViaje::Solicitado);

        app(EnviarPushDeBusquedaAgotada::class)->handle(new BusquedaDeConductorAgotada($viaje->id, 'motivo interno'));

        Http::assertSent(function (PedidoHttp $pedido) use ($viaje): bool {
            $mensaje = $pedido->data()[0];
            $this->assertSame('No encontramos conductor', $mensaje['title']);
            // Mismo `tipo` que los avisos de estado: la app abre el viaje.
            $this->assertSame([
                'tipo' => 'viaje.estado',
                'viaje_id' => $viaje->id,
                'estado' => 'solicitado',
                'motivo' => 'busqueda_agotada',
            ], $mensaje['data']);
            $this->assertStringNotContainsString('motivo interno', json_encode($mensaje));

            return true;
        });

        // Si el viaje ya se canceló, no se avisa.
        // (Sin el modelo: su observador mandaría el push de "Viaje cancelado".)
        Viaje::query()->whereKey($viaje->id)->update(['estado' => EstadoViaje::Cancelado->value]);
        app(EnviarPushDeBusquedaAgotada::class)->handle(new BusquedaDeConductorAgotada($viaje->id, 'motivo'));
        Http::assertSentCount(1);
    }

    public function test_el_supervisor_no_duplica_una_busqueda_que_sigue_reintentando(): void
    {
        $viaje = Viaje::factory()->create([
            'estado' => EstadoViaje::Solicitado,
            'despachado_en' => now()->subMinutes(5),
        ]);

        Queue::fake();
        Cache::put(AsignarConductorJob::claveBusquedaEnCurso($viaje->id), true, now()->addMinute());
        $this->artisan('viajes:supervisar-despacho')->assertSuccessful();
        Queue::assertNotPushed(AsignarConductorJob::class);

        // Si la cadena se cortó (la marca venció), el supervisor la reactiva.
        Cache::forget(AsignarConductorJob::claveBusquedaEnCurso($viaje->id));
        $this->artisan('viajes:supervisar-despacho')->assertSuccessful();
        Queue::assertPushed(AsignarConductorJob::class, fn (AsignarConductorJob $job): bool => $job->viajeId === $viaje->id);
    }

    public function test_el_job_de_asignacion_deja_la_marca_de_busqueda_en_curso(): void
    {
        config(['remiseria.asignacion.max_reintentos_sin_candidatos' => 0]);
        $viaje = Viaje::factory()->create(['estado' => EstadoViaje::Solicitado, 'despachado_en' => now()]);

        AsignarConductorJob::dispatchSync($viaje->id);

        $this->assertTrue(Cache::has(AsignarConductorJob::claveBusquedaEnCurso($viaje->id)));
    }

    // --------------------------------------------- 1. baja de la cuenta

    public function test_el_pasajero_elimina_su_cuenta_y_se_anonimizan_sus_datos(): void
    {
        Queue::fake();
        $cuenta = $this->cliente();
        $personaId = $cuenta->persona_id;
        $dni = $cuenta->persona->dni;
        $email = $cuenta->email;
        $token = $cuenta->createToken('api-token', ['cliente'])->plainTextToken;
        DispositivoPush::query()->create(['cuenta_id' => $cuenta->id, 'plataforma' => 'android', 'token' => self::TOKEN_PUSH]);
        DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'x', 'created_at' => now()]);
        $tarjeta = MedioPagoGuardado::query()->forceCreate([
            'cliente_id' => $personaId,
            'mp_customer_id' => 'cus-1',
            'mp_card_id' => 'card-1',
            'mp_payment_method_id' => 'visa',
            'tipo' => 'credit_card',
            'ultimos_cuatro' => '4242',
            'predeterminado' => true,
            'consentimiento_en' => now(),
            'consentimiento_version' => '1',
        ]);
        $historial = $this->viajeDe($cuenta, EstadoViaje::Finalizado);

        $this->withToken($token)->deleteJson('/api/v1/auth/me', ['password_actual' => self::CLAVE])
            ->assertOk()
            ->assertJsonPath('message', 'Tu cuenta se eliminó.');

        $this->assertDatabaseMissing('cuentas', ['id' => $cuenta->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $cuenta->id]);
        $this->assertDatabaseCount('dispositivos_push', 0);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $email]);
        $this->assertNotNull($tarjeta->fresh()->desvinculado_en);
        Queue::assertPushed(DesvincularMedioDePagoRemotoJob::class, fn ($job): bool => $job->medioId === $tarjeta->id);

        // El historial se conserva, sin datos que identifiquen al pasajero.
        $persona = Persona::query()->findOrFail($personaId);
        $this->assertSame(['BAJA-'.$personaId, 'Usuario', 'eliminado', null], [$persona->dni, $persona->nombre, $persona->apellido, $persona->telefono]);
        $this->assertNotNull($historial->fresh());

        // El token ya no sirve.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Puede volver a registrarse con el mismo DNI y correo.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/register', [
            'dni' => $dni,
            'nombre' => 'Otra',
            'apellido' => 'Vez',
            'email' => $email,
            'password' => self::CLAVE,
            'password_confirmation' => self::CLAVE,
        ])->assertCreated();
    }

    public function test_la_baja_exige_la_contrasena_actual(): void
    {
        $cuenta = $this->cliente();

        $this->actingAs($cuenta)->deleteJson('/api/v1/auth/me')->assertUnprocessable()->assertJsonValidationErrors('password_actual');
        $this->actingAs($cuenta)->deleteJson('/api/v1/auth/me', ['password_actual' => 'otra-clave'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.password_actual.0', 'La contraseña actual es incorrecta.');

        $this->assertDatabaseHas('cuentas', ['id' => $cuenta->id]);
        $this->assertNotSame('Usuario', $cuenta->persona->fresh()->nombre);
    }

    public function test_no_se_puede_eliminar_la_cuenta_con_un_viaje_o_reserva_activos(): void
    {
        foreach ([EstadoViaje::Reservado, EstadoViaje::Solicitado, EstadoViaje::Aceptado, EstadoViaje::EnCurso] as $estado) {
            $cuenta = $this->cliente();
            $viaje = $this->viajeDe($cuenta, $estado);

            $this->actingAs($cuenta)->deleteJson('/api/v1/auth/me', ['password_actual' => self::CLAVE])
                ->assertConflict()
                ->assertJsonPath('viaje_activo_id', $viaje->id);

            $this->assertDatabaseHas('cuentas', ['id' => $cuenta->id]);
        }
    }

    public function test_conductores_y_administradores_no_pueden_eliminarse_solos(): void
    {
        $chofer = Cuenta::factory()->create(['rol' => RolPersona::Conductor, 'password' => Hash::make(self::CLAVE)]);
        Conductor::factory()->create(['persona_id' => $chofer->persona_id]);
        $admin = Cuenta::factory()->create(['rol' => RolPersona::Administrador, 'password' => Hash::make(self::CLAVE)]);

        foreach ([$chofer, $admin] as $cuenta) {
            $this->actingAs($cuenta)->deleteJson('/api/v1/auth/me', ['password_actual' => self::CLAVE])->assertForbidden();
            $this->assertDatabaseHas('cuentas', ['id' => $cuenta->id]);
        }
    }

    public function test_la_baja_requiere_autenticacion(): void
    {
        $this->deleteJson('/api/v1/auth/me', ['password_actual' => self::CLAVE])->assertUnauthorized();
    }

    // ------------------------------------------- 4. correo en español

    public function test_el_correo_de_recuperacion_sale_en_espanol(): void
    {
        config(['mail.default' => 'array', 'app.locale' => 'en']);
        $cuenta = $this->cliente();

        $cuenta->notifyNow(new CodigoRestablecimiento('123456', 15));

        $enviados = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $enviados);
        $html = (string) $enviados->first()->getOriginalMessage()->getHtmlBody();

        $this->assertStringContainsString('123456', $html);
        $this->assertStringContainsString('Saludos, el equipo de Remisería LH', $html);
        $this->assertStringContainsString('Todos los derechos reservados.', $html);
        $this->assertStringNotContainsString('Regards', $html);
        $this->assertStringNotContainsString('All rights reserved', $html);
        // El idioma de la API no cambia.
        $this->assertSame('en', app()->getLocale());
    }
}
