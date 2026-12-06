<?php

declare(strict_types=1);

namespace App\Events;

use App\Events\Contracts\DifusionEnTiempoReal;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * No se encontró conductor para un viaje tras agotar ofertas o reintentos.
 * El viaje sigue "solicitado"; se avisa al panel de despacho para que un
 * administrador decida (reintentar con POST /admin/viajes/{id}/reasignar,
 * contactar al cliente o cancelar).
 *
 * Revisión 2026-12-04 (pruebas de la app): también se emite en el canal del
 * viaje. Antes solo llegaba al panel y la pantalla del pasajero seguía en
 * "Buscando conductor" sin enterarse; ahora la app vuelve a pedir el viaje
 * (que trae busqueda_agotada_en) y muestra el aviso. Con la app cerrada le
 * llega un push (EnviarPushDeBusquedaAgotada).
 */
class BusquedaDeConductorAgotada implements DifusionEnTiempoReal
{
    use Dispatchable, InteractsWithSockets;

    public int $tries = 3;

    public function __construct(
        public readonly int $viajeId,
        public readonly string $motivo,
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('admin.despacho'),
            new PrivateChannel('viaje.'.$this->viajeId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'busqueda.agotada';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'viaje_id' => $this->viajeId,
            'motivo' => $this->motivo,
        ];
    }
}
