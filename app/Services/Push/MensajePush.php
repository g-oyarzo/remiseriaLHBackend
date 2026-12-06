<?php

declare(strict_types=1);

namespace App\Services\Push;

/**
 * Notificación a enviar. `datos` viaja oculto para la app (solo ids y tipo,
 * sin datos personales); título y cuerpo son textos genéricos.
 */
final class MensajePush
{
    /**
     * @param  array<string, scalar|null>  $datos
     */
    public function __construct(
        public readonly string $titulo,
        public readonly string $cuerpo,
        public readonly array $datos,
        public readonly ?int $ttlSegundos = null,
        public readonly bool $prioridadAlta = false,
        public readonly ?string $canalAndroid = null,
    ) {}
}
