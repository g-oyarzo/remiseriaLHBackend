<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BK-09 / BACK-001: dispositivo que recibe notificaciones push.
 */
class DispositivoPush extends Model
{
    protected $table = 'dispositivos_push';

    /** @var list<string> */
    protected $fillable = [
        'cuenta_id',
        'plataforma',
        'proveedor',
        'token',
        'ultimo_uso_en',
        'invalidado_en',
    ];

    /** @var list<string> */
    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'ultimo_uso_en' => 'datetime',
            'invalidado_en' => 'datetime',
        ];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    /**
     * @param  Builder<DispositivoPush>  $query
     * @return Builder<DispositivoPush>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->whereNull('invalidado_en');
    }
}
