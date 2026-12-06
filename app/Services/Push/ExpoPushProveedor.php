<?php

declare(strict_types=1);

namespace App\Services\Push;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * PUSH_DRIVER=expo: Expo Push Service (POST https://exp.host/--/api/v2/push/send).
 * Lotes de hasta 100 mensajes. Los tickets con error `DeviceNotRegistered`
 * devuelven el token como inválido. Un fallo de red no rompe la operación de
 * negocio: se registra y se sigue (el WebSocket sigue siendo el canal
 * principal mientras la app está abierta).
 */
final class ExpoPushProveedor implements ProveedorPush
{
    private const LOTE = 100;

    public function __construct(
        private readonly string $url,
        private readonly ?string $accessToken,
        private readonly float $timeoutSegundos,
    ) {}

    public function enviar(array $tokens, MensajePush $mensaje): array
    {
        $invalidos = [];

        foreach (array_chunk($tokens, self::LOTE) as $lote) {
            $cuerpo = array_map(fn (string $token): array => array_filter([
                'to' => $token,
                'title' => $mensaje->titulo,
                'body' => $mensaje->cuerpo,
                'data' => $mensaje->datos,
                'ttl' => $mensaje->ttlSegundos,
                'priority' => $mensaje->prioridadAlta ? 'high' : 'default',
                'sound' => 'default',
                'channelId' => $mensaje->canalAndroid,
            ], fn ($valor): bool => $valor !== null), $lote);

            try {
                $pedido = Http::timeout($this->timeoutSegundos)->acceptJson()->asJson();
                if ($this->accessToken !== null && $this->accessToken !== '') {
                    $pedido = $pedido->withToken($this->accessToken);
                }
                $respuesta = $pedido->post($this->url, $cuerpo);
            } catch (ConnectionException $e) {
                Log::warning('No se pudo contactar a Expo Push.', ['error' => $e->getMessage()]);

                continue;
            }

            if (! $respuesta->successful()) {
                Log::warning('Expo Push respondió con error.', ['status' => $respuesta->status()]);

                continue;
            }

            foreach ((array) $respuesta->json('data', []) as $indice => $ticket) {
                $error = is_array($ticket) ? ($ticket['details']['error'] ?? null) : null;
                if ($error === 'DeviceNotRegistered' && isset($lote[$indice])) {
                    $invalidos[] = $lote[$indice];
                }
            }
        }

        return $invalidos;
    }
}
