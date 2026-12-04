<?php

namespace App\Notifications;

use App\Models\Regulation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Alguien cambió un proceso (contenido, archivo o información básica) y, por eso, el proceso se
 * quedó sin flujo (ApprovalFlowService::restartAfterChange()). Se avisa a los admins de Procesos
 * para que lo revisen y le vuelvan a asignar el flujo.
 */
class RegulationChangedNeedsFlowNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Regulation $regulation,
        public readonly ?User $editor = null,
        public readonly ?string $previousStatus = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Se hizo un cambio, revísalo y asigna flujo: ' . $this->regulation->name)
            ->view('emails.processes.regulation-changed-needs-flow', [
                'notifiable'     => $notifiable,
                'regulation'     => $this->regulation,
                'editor'         => $this->editor,
                'previousStatus' => $this->previousStatus,
            ]);
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'type'            => 'regulation_changed_needs_flow',
            'regulation_id'   => $this->regulation->id,
            'regulation_name' => $this->regulation->name,
            'editor_id'       => $this->editor?->id,
        ];
    }

    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
