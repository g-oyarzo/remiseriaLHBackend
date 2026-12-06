<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\AsignacionOfrecida;
use App\Services\Push\MensajePush;
use App\Services\Push\NotificadorPush;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * BK-09 / BACK-001 (2026-12-01): push al conductor cuando recibe una oferta,
 * para que no la pierda con la app en segundo plano. El payload no lleva
 * direcciones ni datos del pasajero: la app pide el detalle por REST
 * (GET /conductor/viajes/pendientes). TTL = duración de la oferta.
 */
class EnviarPushDeOferta implements ShouldQueue
{
    public bool $afterCommit = true;

    public function __construct(private readonly NotificadorPush $notificador) {}

    public function handle(AsignacionOfrecida $evento): void
    {
        $datos = $evento->datos;

        $this->notificador->aPersona((int) $datos['conductor_id'], new MensajePush(
            titulo: 'Nuevo viaje disponible',
            cuerpo: 'Tenés una oferta de viaje. Abrí la app para aceptarla.',
            datos: [
                'tipo' => 'asignacion.ofrecida',
                'asignacion_id' => (int) $datos['asignacion_id'],
                'viaje_id' => (int) $datos['viaje_id'],
                'expira_en' => (string) $datos['expira_en'],
            ],
            ttlSegundos: max(1, (int) config('remiseria.asignacion.tiempo_aceptacion_segundos', 30)),
            prioridadAlta: true,
            canalAndroid: 'ofertas',
        ));
    }
}
