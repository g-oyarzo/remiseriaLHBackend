<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\EstadoViaje;
use App\Events\BusquedaDeConductorAgotada;
use App\Models\Viaje;
use App\Services\Push\MensajePush;
use App\Services\Push\NotificadorPush;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Revisión 2026-12-04 (pruebas de la app): push al pasajero cuando no se
 * encontró conductor para su viaje. Antes solo se enteraba el panel de
 * despacho y el pasajero esperaba sin aviso. Sin datos personales.
 */
class EnviarPushDeBusquedaAgotada implements ShouldQueue
{
    public bool $afterCommit = true;

    public function __construct(private readonly NotificadorPush $notificador) {}

    public function handle(BusquedaDeConductorAgotada $evento): void
    {
        $viaje = Viaje::query()->select(['id', 'cliente_id', 'estado'])->find($evento->viajeId);

        // Si entretanto se canceló o un conductor lo aceptó, el aviso ya no
        // corresponde.
        if ($viaje === null || $viaje->cliente_id === null || $viaje->estado !== EstadoViaje::Solicitado) {
            return;
        }

        $this->notificador->aPersona((int) $viaje->cliente_id, new MensajePush(
            titulo: 'No encontramos conductor',
            cuerpo: 'Por ahora no hay conductores disponibles. La central puede reasignar tu viaje o podés cancelarlo.',
            // Mismo `tipo` que los avisos de estado: la app ya sabe abrir el
            // viaje y refrescarlo con él. `motivo` distingue este caso.
            datos: [
                'tipo' => 'viaje.estado',
                'viaje_id' => $viaje->id,
                'estado' => EstadoViaje::Solicitado->value,
                'motivo' => 'busqueda_agotada',
            ],
            prioridadAlta: true,
            canalAndroid: 'viajes',
        ));
    }
}
