<?php

namespace App\Notifications;

use App\Models\AgentAlert;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** E-mail ao corretor. Sem dados de contato do interessado: os detalhes ficam atrás do login. */
class LeadAssignedNotification extends Notification
{
    public function __construct(private AgentAlert $alert, private string $tenantName, private string $url) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->alert->title.' · '.$this->tenantName)
            ->greeting('Olá, '.$notifiable->name.'.')
            ->line($this->alert->title.'.')
            ->line((string) $this->alert->body)
            ->action('Abrir o lead', $this->url)
            ->line('Você recebe este aviso porque faz parte da equipe '.$this->tenantName.'. Para parar, desmarque em Perfil.');
    }
}
