<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\Cuenta;
use App\Models\DispositivoPush;

/**
 * Envía un mensaje a los dispositivos activos de una persona y marca como
 * inválidos los tokens que el proveedor rechaza.
 */
final class NotificadorPush
{
    public function __construct(private readonly ProveedorPush $proveedor) {}

    /** @return int cantidad de dispositivos a los que se envió */
    public function aPersona(int $personaId, MensajePush $mensaje): int
    {
        $cuentaId = Cuenta::query()->where('persona_id', $personaId)->value('id');
        if ($cuentaId === null) {
            return 0;
        }

        /** @var list<string> $tokens */
        $tokens = DispositivoPush::query()
            ->activos()
            ->where('cuenta_id', $cuentaId)
            ->pluck('token')
            ->all();

        if ($tokens === []) {
            return 0;
        }

        $invalidos = $this->proveedor->enviar($tokens, $mensaje);

        if ($invalidos !== []) {
            DispositivoPush::query()->whereIn('token', $invalidos)->update(['invalidado_en' => now()]);
        }

        $validos = array_values(array_diff($tokens, $invalidos));
        if ($validos !== []) {
            DispositivoPush::query()->whereIn('token', $validos)->update(['ultimo_uso_en' => now()]);
        }

        return count($validos);
    }
}
