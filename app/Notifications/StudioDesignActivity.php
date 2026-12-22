<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Aviso in-app (sin correo) de colaboración en un diseño: invitación, cambio de rol, copia de un invitado o comentario nuevo. */
class StudioDesignActivity extends Notification
{
    public function __construct(public readonly string $kind, public readonly string $designId, public readonly string $designName, public readonly string $message) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> `url` genérico (`Notifications/Index` lo usa como enlace): al diseño, salvo si se retiró el acceso (ya no podría abrirlo). */
    public function toArray(object $notifiable): array
    {
        $url = match ($this->kind) {
            'revoked' => null,
            'approval_requested', 'approval_approved', 'approval_rejected' => route('approvals.index', [], false),
            default => route('studio.designs.edit', $this->designId, false),
        };

        return ['type' => 'studio_design_'.$this->kind, 'design_id' => $this->designId, 'excerpt' => mb_substr($this->designName, 0, 80),
            'message' => $this->message, 'url' => $url];
    }
}
