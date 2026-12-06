<?php

declare(strict_types=1);

namespace App\Services\Push;

/**
 * BK-09 / BACK-001: envío de notificaciones push. Driver elegido con
 * PUSH_DRIVER (null por defecto, log, expo), como MAPAS_DRIVER.
 */
interface ProveedorPush
{
    /**
     * @param  list<string>  $tokens
     * @return list<string> tokens que el proveedor informó como no registrados
     */
    public function enviar(array $tokens, MensajePush $mensaje): array;
}
