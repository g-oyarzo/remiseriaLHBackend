<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RolPersona;
use Database\Factories\CuentaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Reemplaza al modelo `User` por defecto de Laravel como modelo de
 * autenticación (ver config/auth.php: providers.users.model).
 */
class Cuenta extends Authenticatable
{
    /** @use HasFactory<CuentaFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $table = 'cuentas';

    /** @var list<string> */
    protected $fillable = [
        'persona_id',
        'email',
        'password',
        'rol',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Seguridad (SEC-04): al cambiar la contraseña o el email se revocan todos
     * los tokens de la cuenta. Si un administrador cambia la contraseña de un
     * conductor porque su cuenta fue comprometida, el atacante pierde el
     * acceso en el momento (antes conservaba su token hasta 24 h).
     */
    protected static function booted(): void
    {
        static::updated(function (self $cuenta): void {
            if ($cuenta->wasChanged(['password', 'email'])) {
                $cuenta->tokens()->delete();
                // BACK-001 (2026-12-01): los dispositivos de push también
                // dejan de recibir avisos de esta cuenta.
                DispositivoPush::query()->where('cuenta_id', $cuenta->id)->delete();
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rol' => RolPersona::class,
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /**
     * @param  Builder<Cuenta>  $query
     * @return Builder<Cuenta>
     */
    public function scopeConRol(Builder $query, RolPersona $rol): Builder
    {
        return $query->where('rol', $rol);
    }
}
