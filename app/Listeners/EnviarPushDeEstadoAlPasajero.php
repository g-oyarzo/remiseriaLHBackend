<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\EstadoViaje;
use App\Events\ViajeCambioEstado;
use App\Models\Viaje;
use App\Services\Push\MensajePush;
use App\Services\Push\NotificadorPush;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * BK-09 / BACK-001 (2026-12-01): push al pasajero cuando su viaje cambia a
 * aceptado, en curso, finalizado o cancelado. Sin datos personales.
 */
class EnviarPushDeEstadoAlPasajero implements ShouldQueue
{
    public bool $afterCommit = true;

    private const TEXTOS = [
        'aceptado' => ['Tu remís está en camino', 'Un conductor aceptó tu viaje.'],
        'en_curso' => ['Viaje iniciado', 'Tu viaje está en curso.'],
        'finalizado' => ['Viaje finalizado', 'Llegaste a destino. Podés ver el detalle y el comprobante.'],
        'cancelado' => ['Viaje cancelado', 'Tu viaje fue cancelado.'],
    ];

    public function __construct(private readonly NotificadorPush $notificador) {}

    public function handle(ViajeCambioEstado $evento): void
    {
        $textos = self::TEXTOS[$evento->estadoNuevo->value] ?? null;
        if ($textos === null) {
            return;
        }

        $clienteId = Viaje::query()->whereKey($evento->viajeId)->value('cliente_id');
        if ($clienteId === null) {
            return;
        }

        $this->notificador->aPersona((int) $clienteId, new MensajePush(
            titulo: $textos[0],
            cuerpo: $textos[1],
            datos: [
                'tipo' => 'viaje.estado',
                'viaje_id' => $evento->viajeId,
                'estado' => $evento->estadoNuevo->value,
            ],
            prioridadAlta: $evento->estadoNuevo === EstadoViaje::Aceptado,
            canalAndroid: 'viajes',
        ));
    }
}
