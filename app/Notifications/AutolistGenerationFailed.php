<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Aviso in-app de que una autolista esta parada (p. ej. cuenta desconectada) o ha omitido alguna franja, con el motivo legible. Guarda
 * escalares, nunca tokens ni URLs firmadas.
 */
class AutolistGenerationFailed extends Notification
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $listName,
        public readonly string $reason,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'autolist_failed',
            'brand_id' => $this->brandId,
            'brand_name' => $this->brandName,
            'message' => $this->reason,
            'excerpt' => mb_substr($this->listName, 0, 80),
            'url' => route('autolists.index', ['brand_id' => $this->brandId], false),
        ];
    }
}
