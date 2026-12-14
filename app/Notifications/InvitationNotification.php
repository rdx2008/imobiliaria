<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InvitationNotification extends Notification
{
    public function __construct(
        private Invitation $invitation,
        private string $plainToken,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Convite para a equipe '.$this->invitation->tenant->name)
            ->line($this->invitation->inviter->name.' convidou você para a equipe '.$this->invitation->tenant->name.' como '.$this->invitation->role->label().'.')
            ->action('Aceitar convite', route('invitations.show', $this->plainToken))
            ->line('O convite expira em 72 horas. Se você não esperava este e-mail, ignore-o.');
    }
}
