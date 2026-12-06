<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\EstadoViaje;
use App\Enums\RolPersona;
use App\Models\Cliente;
use App\Models\Cuenta;
use App\Models\Marca;
use App\Models\Vehiculo;
use App\Models\Viaje;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Cambios aditivos para la app móvil del 2026-11-21 (BK-03 y BK-13).
 */
class ContratoAppMovilTest extends TestCase
{
    use RefreshDatabase;

    private function cliente(): Cuenta
    {
        $cuenta = Cuenta::factory()->create(['rol' => RolPersona::Cliente]);
        Cliente::factory()->create(['persona_id' => $cuenta->persona_id]);

        return $cuenta;
    }

    private function viajeConVehiculo(Cuenta $cliente, string $marca): Viaje
    {
        $vehiculo = Vehiculo::factory()->create(['marca_id' => Marca::factory()->create(['nombre' => $marca])->id]);

        return Viaje::factory()->create([
            'cliente_id' => $cliente->persona_id,
            'vehiculo_id' => $vehiculo->id,
            'estado' => EstadoViaje::Finalizado,
        ]);
    }

    public function test_bk13_el_viaje_trae_la_marca_del_vehiculo_sin_quitar_campos(): void
    {
        $cliente = $this->cliente();
        $viaje = $this->viajeConVehiculo($cliente, 'Chevrolet');

        $this->actingAs($cliente)->getJson("/api/v1/viajes/{$viaje->id}")
            ->assertOk()
            ->assertJsonPath('data.vehiculo.marca', ['id' => $viaje->vehiculo->marca_id, 'nombre' => 'Chevrolet'])
            // Lo que ya existía sigue igual.
            ->assertJsonPath('data.vehiculo.marca_id', $viaje->vehiculo->marca_id)
            ->assertJsonPath('data.vehiculo.patente', $viaje->vehiculo->patente)
            ->assertJsonPath('data.vehiculo.modelo', $viaje->vehiculo->modelo);
    }

    public function test_bk13_el_listado_no_hace_una_consulta_por_viaje(): void
    {
        $cliente = $this->cliente();
        $this->viajeConVehiculo($cliente, 'Marca 1');

        $contar = function () use ($cliente): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($cliente)->getJson('/api/v1/viajes?per_page=20')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $conUno = $contar();
        foreach (range(2, 6) as $i) {
            $this->viajeConVehiculo($cliente, "Marca {$i}");
        }
        $conSeis = $contar();

        $this->assertSame($conUno, $conSeis, 'Cada viaje agrega consultas (N+1).');
        $this->actingAs($cliente)->getJson('/api/v1/viajes?per_page=20')
            ->assertJsonCount(6, 'data')
            ->assertJsonStructure(['data' => [['vehiculo' => ['marca' => ['id', 'nombre']]]], 'current_page', 'last_page', 'per_page', 'total']);
    }

    public function test_filtros_con_formato_inesperado_no_rompen_el_listado(): void
    {
        $cliente = $this->cliente();
        $this->viajeConVehiculo($cliente, 'Fiat');

        // Antes: TypeError en EstadoViaje::tryFrom(array) → 500. Un valor que
        // no es un texto se ignora, igual que un estado desconocido.
        $this->actingAs($cliente)->getJson('/api/v1/viajes?estado[]=finalizado&tipo[]=actual')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($cliente)->getJson('/api/v1/viajes?estado=inexistente')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($cliente)->getJson('/api/v1/viajes?estado=finalizado')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($cliente)->getJson('/api/v1/viajes?estado=cancelado')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_bk13_un_viaje_sin_vehiculo_sigue_devolviendo_null(): void
    {
        $cliente = $this->cliente();
        $viaje = Viaje::factory()->create(['cliente_id' => $cliente->persona_id, 'vehiculo_id' => null, 'estado' => EstadoViaje::Solicitado]);

        $this->actingAs($cliente)->getJson("/api/v1/viajes/{$viaje->id}")
            ->assertOk()
            ->assertJsonPath('data.vehiculo', null);
    }
}
