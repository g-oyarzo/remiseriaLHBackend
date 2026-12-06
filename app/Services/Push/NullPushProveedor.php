<?php

declare(strict_types=1);

namespace App\Services\Push;

/** PUSH_DRIVER=null (por defecto): no envía nada. */
final class NullPushProveedor implements ProveedorPush
{
    public function enviar(array $tokens, MensajePush $mensaje): array
    {
        return [];
    }
}
