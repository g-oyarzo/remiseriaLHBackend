<?php

declare(strict_types=1);

namespace Tests\Feature\Sesion2;

use App\Enums\EstadoPago;
use App\Enums\EstadoViaje;
use App\Enums\MetodoPago;
use App\Enums\RolPersona;
use App\Events\ViajeCambioEstado;
use App\Events\ViajeCreado;
use App\Models\Administrador;
use App\Models\Cliente;
use App\Models\Conductor;
use App\Models\Cuenta;
use App\Models\Marca;
use App\Models\Pago;
use App\Models\Persona;
use App\Models\Vehiculo;
use App\Models\Viaje;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Sesión 2 (2026-12-01): BACK-004, BACK-005, BACK-006, BACK-007, BACK-008,
 * BACK-009 y BACK-012. Todos los cambios son aditivos.
 */
class FuncionesSesion2Test extends TestCase
{
    use RefreshDatabase;

    private function cuenta(RolPersona $rol): Cuenta
    {
        $cuenta = Cuenta::factory()->create(['rol' => $rol]);

        match ($rol) {
            RolPersona::Cliente => Cliente::factory()->create(['persona_id' => $cuenta->persona_id]),
            RolPersona::Conductor => Conductor::factory()->create(['persona_id' => $cuenta->persona_id]),
            RolPersona::Administrador => null,
        };

        return $cuenta;
    }

    private function admin(): Cuenta
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Administrador]);
        Administrador::query()->create(['persona_id' => $cuenta->persona_id]);

        return $cuenta;
    }

    // ---------------------------------------------------------------- BACK-004

    public function test_back004_varios_estados_con_arreglo(): void
    {
        $cliente = $this->cuenta(RolPersona::Cliente);
        foreach ([EstadoViaje::Aceptado, EstadoViaje::EnCurso, EstadoViaje::Finalizado, EstadoViaje::Cancelado] as $estado) {
            Viaje::factory()->create(['cliente_id' => $cliente->persona_id, 'estado' => $estado]);
        }

        $estados = collect($this->actingAs($cliente)
            ->getJson('/api/v1/viajes?estado[]=aceptado&estado[]=en_curso&estado[]=desconocido')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->json('data'))->pluck('estado')->sort()->values()->all();

        $this->assertSame(['aceptado', 'en_curso'], $estados);

        // Un solo estado sigue funcionando igual.
        $this->actingAs($cliente)->getJson('/api/v1/viajes?estado=finalizado')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_back004_filtros_de_admin_y_que_el_cliente_no_vea_viajes_ajenos(): void
    {
        $admin = $this->admin();
        $c1 = $this->cuenta(RolPersona::Cliente);
        $c2 = $this->cuenta(RolPersona::Cliente);

        Viaje::factory()->create(['cliente_id' => $c1->persona_id, 'fecha_viaje' => '2026-11-10 10:00:00', 'canal' => 'telefono']);
        Viaje::factory()->create(['cliente_id' => $c1->persona_id, 'fecha_viaje' => '2026-11-20 10:00:00', 'canal' => 'app']);
        Viaje::factory()->create(['cliente_id' => $c2->persona_id, 'fecha_viaje' => '2026-11-20 12:00:00', 'canal' => 'app']);

        $this->actingAs($admin)->getJson("/api/v1/viajes?cliente_id={$c1->persona_id}")->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($admin)->getJson('/api/v1/viajes?fecha_desde=2026-11-15&fecha_hasta=2026-11-30')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($admin)->getJson('/api/v1/viajes?canal=telefono')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin)->getJson('/api/v1/viajes?fecha_desde=2026-11-30&fecha_hasta=2026-11-01')->assertUnprocessable();

        // Un cliente que manda cliente_id ajeno sigue viendo solo lo suyo.
        $this->actingAs($c1)->getJson("/api/v1/viajes?cliente_id={$c2->persona_id}")->assertOk()->assertJsonCount(2, 'data');
    }

    // ---------------------------------------------------- BACK-005 / BACK-012

    public function test_back005_back012_login_y_me_traen_el_perfil_con_la_marca(): void
    {
        $marca = Marca::factory()->create(['nombre' => 'Chevrolet']);
        $vehiculo = Vehiculo::factory()->create(['marca_id' => $marca->id]);
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Conductor, 'password' => Hash::make('secreto-123')]);
        Conductor::factory()->create(['persona_id' => $cuenta->persona_id, 'vehiculo_id' => $vehiculo->id]);

        $this->postJson('/api/v1/auth/login', ['email' => $cuenta->email, 'password' => 'secreto-123'])
            ->assertOk()
            // Claves anteriores intactas.
            ->assertJsonPath('data.cuenta.id', $cuenta->id)
            ->assertJsonPath('data.cuenta.rol', 'conductor')
            ->assertJsonPath('data.cuenta.persona.id', $cuenta->persona_id)
            // Nuevo: subtipo con vehículo y marca.
            ->assertJsonPath('data.cuenta.conductor.vehiculo.marca.nombre', 'Chevrolet');

        $this->actingAs($cuenta)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.conductor.vehiculo.marca.nombre', 'Chevrolet')
            ->assertJsonMissingPath('data.password');
    }

    // ---------------------------------------------------------------- BACK-006

    public function test_back006_resumen_del_conductor_solo_con_sus_cobros_confirmados(): void
    {
        $chofer = $this->cuenta(RolPersona::Conductor);
        $otro = $this->cuenta(RolPersona::Conductor);
        $hoy = now();

        $v1 = Viaje::factory()->create(['conductor_id' => $chofer->persona_id, 'estado' => EstadoViaje::Finalizado, 'finalizado_en' => $hoy, 'calificacion' => 5]);
        Pago::factory()->create(['viaje_id' => $v1->id, 'metodo_pago' => MetodoPago::Efectivo, 'monto' => '1500.50', 'estado' => EstadoPago::Confirmado]);
        $v2 = Viaje::factory()->create(['conductor_id' => $chofer->persona_id, 'estado' => EstadoViaje::Finalizado, 'finalizado_en' => $hoy, 'calificacion' => 4]);
        Pago::factory()->create(['viaje_id' => $v2->id, 'metodo_pago' => MetodoPago::Qr, 'monto' => '2000.00', 'estado' => EstadoPago::Confirmado]);
        $v3 = Viaje::factory()->create(['conductor_id' => $chofer->persona_id, 'estado' => EstadoViaje::Finalizado, 'finalizado_en' => $hoy, 'calificacion' => null]);
        Pago::factory()->pendiente()->create(['viaje_id' => $v3->id, 'metodo_pago' => MetodoPago::TarjetaCredito, 'monto' => '999.00']);
        // De otro conductor y de otro día: no cuentan.
        $v4 = Viaje::factory()->create(['conductor_id' => $otro->persona_id, 'estado' => EstadoViaje::Finalizado, 'finalizado_en' => $hoy]);
        Pago::factory()->create(['viaje_id' => $v4->id, 'monto' => '5000.00']);
        Viaje::factory()->create(['conductor_id' => $chofer->persona_id, 'estado' => EstadoViaje::Finalizado, 'finalizado_en' => $hoy->copy()->subDays(3)]);

        $this->actingAs($chofer)->getJson('/api/v1/conductor/resumen')
            ->assertOk()
            ->assertJsonPath('data.viajes_finalizados', 3)
            ->assertJsonPath('data.monto_cobrado', '3500.50')
            ->assertJsonPath('data.por_metodo_pago.efectivo', '1500.50')
            ->assertJsonPath('data.por_metodo_pago.qr', '2000.00')
            ->assertJsonPath('data.por_metodo_pago.tarjetaCredito', '0.00')
            ->assertJsonPath('data.calificacion_promedio', 4.5);

        $desde = $hoy->copy()->subDays(5)->toDateString();
        $this->actingAs($chofer)->getJson("/api/v1/conductor/resumen?desde={$desde}")
            ->assertOk()->assertJsonPath('data.viajes_finalizados', 4);

        $this->actingAs($chofer)->getJson('/api/v1/conductor/resumen?desde=2020-01-01&hasta=2026-12-01')->assertUnprocessable();
        $this->actingAs($this->cuenta(RolPersona::Cliente))->getJson('/api/v1/conductor/resumen')->assertForbidden();
    }

    // ---------------------------------------------------------------- BACK-007

    public function test_back007_busqueda_alta_y_edicion_de_clientes(): void
    {
        $admin = $this->admin();
        $buscado = $this->cuenta(RolPersona::Cliente);
        $buscado->persona->update(['nombre' => 'Zoe', 'apellido' => 'Quintana_Unica', 'dni' => '30111222']);
        $this->cuenta(RolPersona::Cliente);

        $this->actingAs($admin)->getJson('/api/v1/admin/clientes?q=Quintana_Unica')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin)->getJson('/api/v1/admin/clientes?q=30111')->assertOk()->assertJsonCount(1, 'data');
        // El comodín "_" se escapa: "Quintana_" no coincide con "QuintanaX".
        $this->actingAs($admin)->getJson('/api/v1/admin/clientes?q=%25')->assertOk()->assertJsonCount(0, 'data');

        $id = $this->actingAs($admin)->postJson('/api/v1/admin/clientes', [
            'dni' => '40123456', 'nombre' => 'Ana', 'apellido' => 'Pérez', 'telefono' => '221 555-1234',
        ])->assertCreated()->assertJsonPath('data.persona.dni', '40123456')->json('data.persona_id');

        $this->assertNull(Cuenta::query()->where('persona_id', $id)->first(), 'El alta del admin no crea credenciales.');

        $this->actingAs($admin)->postJson('/api/v1/admin/clientes', ['dni' => '40123456', 'nombre' => 'X', 'apellido' => 'Y'])
            ->assertUnprocessable()->assertJsonValidationErrors('dni');

        $this->actingAs($admin)->putJson("/api/v1/admin/clientes/{$id}", ['dni' => '40123456', 'nombre' => 'Ana María', 'apellido' => 'Pérez'])
            ->assertOk()->assertJsonPath('data.persona.nombre', 'Ana María');

        $this->assertSame('Ana María', Persona::query()->find($id)->nombre);
        $this->actingAs($buscado)->postJson('/api/v1/admin/clientes', ['dni' => '1'])->assertForbidden();
    }

    // ---------------------------------------------------------------- BACK-008

    public function test_back008_viaje_creado_y_cambio_de_estado_llegan_al_panel(): void
    {
        Event::fake([ViajeCreado::class, ViajeCambioEstado::class]);

        $viaje = Viaje::factory()->create();
        Event::assertDispatched(ViajeCreado::class, function (ViajeCreado $e) use ($viaje): bool {
            $this->assertSame(['private-admin.despacho'], array_map('strval', $e->broadcastOn()));
            $this->assertSame('viaje.creado', $e->broadcastAs());
            $this->assertEqualsCanonicalizing(['viaje_id', 'estado', 'tipo', 'canal'], array_keys($e->broadcastWith()));

            return $e->viajeId === $viaje->id;
        });

        $viaje->update(['estado' => EstadoViaje::Cancelado]);
        Event::assertDispatched(ViajeCambioEstado::class, function (ViajeCambioEstado $e) use ($viaje): bool {
            return $e->viajeId === $viaje->id
                && in_array('private-admin.despacho', array_map('strval', $e->broadcastOn()), true);
        });
    }

    // ---------------------------------------------------------------- BACK-009

    public function test_back009_cors_expone_retry_after_y_content_disposition(): void
    {
        $respuesta = $this->withHeaders(['Origin' => 'http://panel.test'])->getJson('/api/v1/marcas');

        $expuestas = strtolower((string) $respuesta->headers->get('Access-Control-Expose-Headers'));
        $this->assertStringContainsString('retry-after', $expuestas);
        $this->assertStringContainsString('content-disposition', $expuestas);
    }
}
