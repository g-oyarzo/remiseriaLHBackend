<?php

declare(strict_types=1);

namespace App\Services\Push;

use Illuminate\Support\Facades\Log;

/** PUSH_DRIVER=log (desarrollo): registra el envío sin los tokens. */
final class LogPushProveedor implements ProveedorPush
{
    public function enviar(array $tokens, MensajePush $mensaje): array
    {
        Log::info('Push (driver log).', [
            'destinatarios' => count($tokens),
            'titulo' => $mensaje->titulo,
            'datos' => $mensaje->datos,
        ]);

        return [];
    }
}
