<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avisa a la direccion ANTERIOR de que la cuenta ha cambiado de correo: con el nuevo se puede restablecer la contrasena, asi que quien
 * perdio la cuenta tiene que enterarse. No lleva la direccion nueva. Por cola (`publish`, como PasskeyAdded) y solo `mail`.
 */
class AccountEmailChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 120;

    public readonly string $maskedIp;

    public function __construct(public readonly string $at, ?string $ip)
    {
        $this->maskedIp = PasskeyAdded::maskIp($ip);
        $this->onQueue((string) config('publishing.queue', 'publish'));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Ha cambiado el correo de tu cuenta')
            ->line("El {$this->at} se cambió el correo de tu cuenta desde una IP aproximada {$this->maskedIp}. Esta dirección ya no sirve para entrar ni para restablecer la contraseña.")
            ->line('Si has sido tú, no tienes que hacer nada.')
            ->line('Si no has sido tú, escribe cuanto antes a '.config('legal.contact_email').' para recuperar la cuenta.');
    }
}
