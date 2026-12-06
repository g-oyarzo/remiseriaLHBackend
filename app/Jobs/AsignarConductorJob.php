<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Viaje;
use App\Services\Asignacion\AsignadorConductores;
use App\Services\Asignacion\ResultadoBusqueda;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Job de asignación automática de conductor (CU 03).
 *
 * Si no hay candidatos se vuelve a encolar con una demora, ampliando el
 * radio de búsqueda en cada intento, hasta
 * max_reintentos_sin_candidatos veces; después la búsqueda se marca como
 * agotada y se avisa al administrador. Ejecutar el job varias veces para el
 * mismo viaje es seguro: el servicio bloquea el viaje y no crea una segunda
 * oferta si ya hay una vigente.
 */
class AsignarConductorJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 15];

    public function __construct(
        public readonly int $viajeId,
        public readonly int $reintentoSinCandidatos = 0,
    ) {
        $this->afterCommit();
    }

    /**
     * Clave de caché que indica que la cadena de reintentos de este viaje está viva.
     * viajes:supervisar-despacho no reactiva los viajes marcados: antes
     * abría una cadena nueva por minuto mientras la original seguía
     * reintentando (hasta ~10 cadenas paralelas por viaje sin conductores).
     */
    public static function claveBusquedaEnCurso(int $viajeId): string
    {
        return 'asignacion:busqueda-en-curso:'.$viajeId;
    }

    public function handle(AsignadorConductores $asignador): void
    {
        Cache::put(
            self::claveBusquedaEnCurso($this->viajeId),
            true,
            now()->addSeconds(2 * max(30, (int) config('remiseria.asignacion.reintento_sin_candidatos_segundos'))),
        );

        if ($asignador->buscarYOfrecer($this->viajeId, $this->reintentoSinCandidatos) !== ResultadoBusqueda::SinCandidatos) {
            return;
        }

        if ($this->reintentoSinCandidatos < (int) config('remiseria.asignacion.max_reintentos_sin_candidatos')) {
            self::dispatch($this->viajeId, $this->reintentoSinCandidatos + 1)
                ->delay(now()->addSeconds((int) config('remiseria.asignacion.reintento_sin_candidatos_segundos')));

            return;
        }

        $viaje = Viaje::query()->find($this->viajeId);

        if ($viaje !== null && $viaje->busqueda_agotada_en === null) {
            $asignador->marcarAgotada($viaje, 'No hubo conductores disponibles cerca del origen.');
        }
    }
}
