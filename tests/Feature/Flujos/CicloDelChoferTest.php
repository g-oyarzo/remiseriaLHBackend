<?php

declare(strict_types=1);

namespace Tests\Feature\Flujos;

use App\Enums\EstadoAsignacion;
use App\Enums\EstadoPago;
use App\Enums\EstadoViaje;
use App\Enums\RolPersona;
use App\Events\AsignacionOfrecida;
use App\Events\NuevoMensajeViaje;
use App\Events\PagoActualizado;
use App\Events\UbicacionConductorActualizada;
use App\Events\ViajeCambioEstado;
use App\Jobs\ExpirarAsignacionJob;
use App\Models\AsignacionViaje;
use App\Models\Cliente;
use App\Models\Conductor;
use App\Models\Cuenta;
use App\Models\Marca;
use App\Models\Tarifa;
use App\Models\Vehiculo;
use App\Models\Viaje;
use App\Services\Asignacion\AsignadorConductores;
use App\Services\Mapas\ProveedorDistancia;
use App\Services\Mapas\Ruta;
use App\ValueObjects\Coordinate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * BK-17 / ciclo del chofer (2026-11-21): el recorrido completo que hace la
 * app móvil, en el orden documentado, con los payloads de tiempo real que
 * consume (docs/cambios-para-frontend.md, FrontEndApp CONTRATOS_BACKEND.md).
 *
 * solicitar → asignacion.ofrecida → aceptar → chat → ubicación → iniciar →
 * destino → finalizar (geocerca) → cobro en efectivo → comprobante → calificar.
 */
class CicloDelChoferTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGEN = ['lat' => -34.9214, 'lng' => -57.9545];

    private const DESTINO = ['lat' => -34.9057, 'lng' => -57.9542];

    private Cuenta $pasajera;

    private Cuenta $chofer;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'remiseria.asignacion.tiempo_aceptacion_segundos' => 30,
            'remiseria.asignacion.max_reintentos_sin_candidatos' => 0,
            'remiseria.finalizacion.radio_tolerancia_metros' => 100,
            'remiseria.finalizacion.ubicacion_vigencia_segundos' => 60,
        ]);

        // Solo se interceptan las difusiones (para inspeccionar el payload) y
        // el vencimiento de la oferta (con la cola sync correría en el acto).
        Event::fake([
            AsignacionOfrecida::class,
            ViajeCambioEstado::class,
            UbicacionConductorActualizada::class,
            NuevoMensajeViaje::class,
            PagoActualizado::class,
        ]);
        Queue::fake([ExpirarAsignacionJob::class]);

        Tarifa::factory()->create(['precio_base' => 1500, 'precio_por_km' => 350]);
        $this->app->instance(ProveedorDistancia::class, new class implements ProveedorDistancia
        {
            public function calcularRuta(Coordinate $origen, Coordinate $destino): Ruta
            {
                return new Ruta(1800, 300, 'ors');
            }
        });

        $this->pasajera = Cuenta::factory()->create(['rol' => RolPersona::Cliente]);
        Cliente::factory()->create(['persona_id' => $this->pasajera->persona_id]);

        $this->chofer = Cuenta::factory()->create(['rol' => RolPersona::Conductor]);
        $vehiculo = Vehiculo::factory()->create(['marca_id' => Marca::factory()->create(['nombre' => 'Chevrolet'])->id]);
        // En la terminal (destino), con GPS reciente: candidato a ~1,75 km del origen.
        Conductor::factory()->disponibleEn(Coordinate::fromArray(self::DESTINO))
            ->create(['persona_id' => $this->chofer->persona_id, 'vehiculo_id' => $vehiculo->id, 'calificacion' => 4.5]);
    }

    /** @param  array<string, mixed>  $payload */
    private function assertClaves(array $esperadas, array $payload): void
    {
        $this->assertEqualsCanonicalizing($esperadas, array_keys($payload));
    }

    private function ping(float $lat, float $lng): void
    {
        $this->actingAs($this->chofer)->postJson('/api/v1/conductor/ubicacion', ['lat' => $lat, 'lng' => $lng, 'precision_metros' => 8])
            ->assertOk()
            ->assertJsonStructure(['data' => ['lat', 'lng', 'registrado_en']]);
    }

    public function test_ciclo_completo_del_chofer_con_los_eventos_que_consume_la_app(): void
    {
        // 1. Cotizar (BK-03: proveedor_mapas) y solicitar.
        $cotizacion = $this->actingAs($this->pasajera)->postJson('/api/v1/viajes/cotizar', [
            'origen_lat' => self::ORIGEN['lat'], 'origen_lng' => self::ORIGEN['lng'],
            'destino_lat' => self::DESTINO['lat'], 'destino_lng' => self::DESTINO['lng'], 'reserva' => false,
        ])->assertOk()->assertJsonPath('data.proveedor_mapas', 'ors')->json('data');

        $viajeId = $this->actingAs($this->pasajera)->postJson('/api/v1/cliente/viajes/solicitar', [
            'origen_lat' => self::ORIGEN['lat'], 'origen_lng' => self::ORIGEN['lng'],
            'destino_lat' => self::DESTINO['lat'], 'destino_lng' => self::DESTINO['lng'],
            'metodo_pago' => 'efectivo', 'cotizacion_id' => $cotizacion['cotizacion_id'],
            'origen_calle' => 'Plaza Moreno', 'origen_localidad' => 'La Plata',
            'destino_calle' => 'Calle 42', 'destino_numero' => '401', 'destino_localidad' => 'La Plata',
        ])->assertCreated()->assertJsonPath('data.estado', 'solicitado')->json('data.id');

        // 2. La oferta se difunde por private-conductor.{id} con el payload del contrato.
        Event::assertDispatched(AsignacionOfrecida::class, function (AsignacionOfrecida $e) use ($viajeId, $cotizacion): bool {
            $this->assertSame(["private-conductor.{$this->chofer->persona_id}"], array_map('strval', $e->broadcastOn()));
            $this->assertSame('asignacion.ofrecida', $e->broadcastAs());
            $this->assertClaves(['asignacion_id', 'viaje_id', 'conductor_id', 'expira_en', 'distancia_al_origen_metros', 'origen', 'destino',
                'origen_direccion', 'destino_direccion', 'costo_estimado', 'metodo_pago'], $e->broadcastWith());
            $this->assertSame($cotizacion['monto'], $e->broadcastWith()['costo_estimado']);

            return $e->broadcastWith()['viaje_id'] === $viajeId;
        });
        Queue::assertPushed(ExpirarAsignacionJob::class);

        $this->actingAs($this->chofer)->getJson('/api/v1/conductor/viajes/pendientes?per_page=20')
            ->assertOk()
            ->assertJsonPath('data.0.id', $viajeId)
            ->assertJsonStructure(['data' => [['asignacion' => ['id', 'expira_en', 'distancia_metros']]], 'current_page', 'per_page', 'total']);

        // 3. Aceptar.
        $this->actingAs($this->chofer)->postJson("/api/v1/conductor/viajes/{$viajeId}/aceptar")
            ->assertOk()->assertJsonPath('data.estado', 'aceptado');
        $this->assertEstadoDifundido($viajeId, EstadoViaje::Aceptado);

        // 4. Chat (solo en aceptado / en_curso).
        $this->actingAs($this->pasajera)->postJson("/api/v1/viajes/{$viajeId}/mensajes", ['contenido' => 'Estoy en la esquina'])->assertCreated();
        Event::assertDispatched(NuevoMensajeViaje::class, function (NuevoMensajeViaje $e) use ($viajeId): bool {
            $this->assertSame(["private-viaje.{$viajeId}"], array_map('strval', $e->broadcastOn()));
            $this->assertSame('mensaje.nuevo', $e->broadcastAs());
            $this->assertClaves(['id', 'viaje_id', 'emisor_persona_id', 'receptor_persona_id', 'contenido', 'leido', 'created_at'], $e->broadcastWith());

            return $e->mensaje->viaje_id === $viajeId;
        });
        $this->actingAs($this->chofer)->postJson("/api/v1/viajes/{$viajeId}/mensajes", ['contenido' => 'Voy en camino'])->assertCreated();
        $this->actingAs($this->pasajera)->patchJson("/api/v1/viajes/{$viajeId}/mensajes/marcar-leidos")->assertOk();

        // 5. Ir al origen (sin superar el tope de velocidad) e iniciar.
        $this->travel(60)->seconds();
        $this->ping(self::ORIGEN['lat'], self::ORIGEN['lng']);
        Event::assertDispatched(UbicacionConductorActualizada::class, function (UbicacionConductorActualizada $e) use ($viajeId): bool {
            if ($e->viajeActivoId !== $viajeId) {
                return false;
            }
            $this->assertContains("private-viaje.{$viajeId}", array_map('strval', $e->broadcastOn()));
            $this->assertContains("private-conductor.{$this->chofer->persona_id}", array_map('strval', $e->broadcastOn()));
            $this->assertSame('ubicacion.actualizada', $e->broadcastAs());
            $this->assertClaves(['conductor_id', 'ubicacion', 'viaje_id', 'registrado_en'], $e->broadcastWith());
            $this->assertClaves(['lat', 'lng'], $e->broadcastWith()['ubicacion']);

            return true;
        });

        $this->actingAs($this->chofer)->patchJson("/api/v1/conductor/viajes/{$viajeId}/iniciar")->assertOk();
        $this->assertEstadoDifundido($viajeId, EstadoViaje::EnCurso);

        // 6. Llegar al destino y finalizar (geocerca de 100 m, GPS < 60 s).
        $this->travel(60)->seconds();
        $this->ping(self::DESTINO['lat'], self::DESTINO['lng']);
        $costoFinal = $this->actingAs($this->chofer)->postJson("/api/v1/conductor/viajes/{$viajeId}/finalizar", self::DESTINO)
            ->assertOk()
            ->assertJsonPath('data.estado', 'finalizado')
            ->json('data.costo_final');
        $this->assertSame($cotizacion['monto'], $costoFinal, 'El precio final debe ser el cotizado.');
        $this->assertEstadoDifundido($viajeId, EstadoViaje::Finalizado);

        // 7. Cobro en efectivo: importe exacto.
        $this->actingAs($this->chofer)->postJson("/api/v1/conductor/viajes/{$viajeId}/pago", ['metodo_pago' => 'efectivo', 'monto' => '1.00'])
            ->assertUnprocessable()
            ->assertJsonPath('importe_esperado', $costoFinal);
        $this->actingAs($this->chofer)->postJson("/api/v1/conductor/viajes/{$viajeId}/pago", ['metodo_pago' => 'efectivo', 'monto' => $costoFinal])
            ->assertCreated()
            ->assertJsonPath('data.estado', 'confirmado');
        Event::assertDispatched(PagoActualizado::class, function (PagoActualizado $e) use ($viajeId): bool {
            $this->assertSame(["private-viaje.{$viajeId}"], array_map('strval', $e->broadcastOn()));
            $this->assertSame('pago.actualizado', $e->broadcastAs());
            $this->assertClaves(['viaje_id', 'pago_id', 'estado'], $e->broadcastWith());

            return $e->viajeId === $viajeId && $e->estado === EstadoPago::Confirmado;
        });

        // 8. Comprobante PDF, calificación y chat cerrado.
        $pdf = $this->actingAs($this->pasajera)->get("/api/v1/viajes/{$viajeId}/comprobante")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());

        $this->actingAs($this->pasajera)->patchJson("/api/v1/cliente/viajes/{$viajeId}/calificar", ['calificacion' => 5])->assertOk();
        $this->actingAs($this->pasajera)->patchJson("/api/v1/cliente/viajes/{$viajeId}/calificar", ['calificacion' => 1])->assertStatus(409);
        $this->actingAs($this->pasajera)->postJson("/api/v1/viajes/{$viajeId}/mensajes", ['contenido' => 'tarde'])->assertStatus(409);

        // 9. Estado final en la base.
        $viaje = Viaje::query()->with('pago')->findOrFail($viajeId);
        $this->assertSame(EstadoViaje::Finalizado, $viaje->estado);
        $this->assertSame($this->chofer->persona_id, $viaje->conductor_id);
        $this->assertSame(5, (int) $viaje->calificacion);
        $this->assertSame(EstadoPago::Confirmado, $viaje->pago->estado);
        $this->assertSame(EstadoAsignacion::Aceptada, AsignacionViaje::query()->where('viaje_id', $viajeId)->sole()->estado);
        $this->assertSame(1, DB::table('comprobantes')->where('viaje_id', $viajeId)->count());

        // BK-13: el detalle trae la marca del vehículo.
        $this->actingAs($this->pasajera)->getJson("/api/v1/viajes/{$viajeId}")
            ->assertOk()
            ->assertJsonPath('data.vehiculo.marca.nombre', 'Chevrolet');
    }

    public function test_la_oferta_vencida_no_se_vuelve_a_ofrecer_al_mismo_chofer(): void
    {
        $viajeId = $this->actingAs($this->pasajera)->postJson('/api/v1/cliente/viajes/solicitar', [
            'origen_lat' => self::ORIGEN['lat'], 'origen_lng' => self::ORIGEN['lng'],
            'destino_lat' => self::DESTINO['lat'], 'destino_lng' => self::DESTINO['lng'],
            'metodo_pago' => 'efectivo', 'origen_calle' => 'Plaza Moreno', 'destino_calle' => 'Calle 42',
        ])->assertCreated()->json('data.id');
        $asignacion = AsignacionViaje::query()->where('viaje_id', $viajeId)->sole();

        // Regla vigente (AsignadorConductores::candidatos): quien ya tuvo una
        // oferta de ese viaje no vuelve a ser candidato.
        $this->travel(31)->seconds();
        (new ExpirarAsignacionJob($asignacion->id))->handle(app(AsignadorConductores::class));

        $this->assertSame(EstadoAsignacion::Expirada, $asignacion->fresh()->estado);
        $this->assertSame(1, AsignacionViaje::query()->where('viaje_id', $viajeId)->count());
        $this->assertSame(EstadoViaje::Solicitado, Viaje::query()->findOrFail($viajeId)->estado);
    }

    private function assertEstadoDifundido(int $viajeId, EstadoViaje $estado): void
    {
        Event::assertDispatched(ViajeCambioEstado::class, function (ViajeCambioEstado $e) use ($viajeId, $estado): bool {
            if ($e->viajeId !== $viajeId || $e->estadoNuevo !== $estado) {
                return false;
            }
            // BACK-008 (2026-12-01, aditivo): también al panel de despacho.
            $this->assertSame(["private-viaje.{$viajeId}", 'private-admin.despacho'], array_map('strval', $e->broadcastOn()));
            $this->assertSame('viaje.estado', $e->broadcastAs());
            $this->assertSame(['viaje_id' => $viajeId, 'estado' => $estado->value, 'conductor_id' => $this->chofer->persona_id], $e->broadcastWith());

            return true;
        });
    }
}
