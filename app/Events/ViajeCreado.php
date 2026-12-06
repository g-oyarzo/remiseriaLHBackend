<?php

declare(strict_types=1);

namespace App\Events;

use App\Events\Contracts\DifusionEnTiempoReal;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * BACK-008 (2026-12-01): aviso al panel de despacho de que se registró un
 * viaje (app o teléfono). Es un evento propio y no ViajeCambioEstado porque
 * este último tiene listeners (cobro automático, etc.) que no deben correr
 * al crear un viaje. Solo ids, estado, tipo y canal: sin datos personales.
 */
class ViajeCreado implements DifusionEnTiempoReal
{
    use Dispatchable, InteractsWithSockets;

    public int $tries = 3;

    public function __construct(
        public readonly int $viajeId,
        public readonly string $estado,
        public readonly string $tipo,
        public readonly ?string $canal = null,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('admin.despacho')];
    }

    public function broadcastAs(): string
    {
        return 'viaje.creado';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'viaje_id' => $this->viajeId,
            'estado' => $this->estado,
            'tipo' => $this->tipo,
            'canal' => $this->canal,
        ];
    }
}
