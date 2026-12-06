<?php

declare(strict_types=1);

namespace App\Services\Viajes;

use RuntimeException;

/**
 * El pasajero pidió un viaje inmediato desde la app teniendo otro viaje
 * activo (solicitado, aceptado o en curso). Las reservas a futuro no cuentan:
 * se puede pedir un viaje ahora y tener reservas para otro día.
 */
final class ViajeActivoExistente extends RuntimeException
{
    public function __construct(public readonly int $viajeId)
    {
        parent::__construct('Ya tenés un viaje en curso. Cancelalo o esperá a que termine para pedir otro.');
    }
}
