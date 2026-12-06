<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * BK-01 / BACK-002 (2026-12-01): correo con el código para restablecer la
 * contraseña. Va en cola para que la respuesta de "olvidé mi contraseña"
 * tarde lo mismo exista o no el email (no permite enumerar cuentas).
 */
class CodigoRestablecimiento extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $codigo,
        public readonly int $minutosDeVigencia,
    ) {
        $this->afterCommit();
        // Revisión 2026-12-04: el correo salía con los textos de la plantilla
        // de Laravel en inglés ("Regards", "All rights reserved"). Se fuerza
        // el español solo para este correo (lang/es.json) sin cambiar
        // APP_LOCALE, que afectaría a los mensajes de validación de la API.
        $this->locale('es');
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Código para restablecer tu contraseña — Remisería LH')
            ->greeting('Hola')
            ->line('Recibimos un pedido para restablecer la contraseña de tu cuenta.')
            ->line("Tu código es: {$this->codigo}")
            ->line("Vence en {$this->minutosDeVigencia} minutos y sirve una sola vez.")
            ->line('Si no lo pediste, ignorá este correo: tu contraseña no cambia.')
            ->salutation('Saludos, el equipo de Remisería LH');
    }
}
