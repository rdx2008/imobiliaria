<?php

namespace App\Support\WhatsApp;

use App\Models\MessageTemplate;
use App\Models\WhatsappNumber;

/** Saída de mensagens pelo WhatsApp. Devolve o wamid da mensagem aceita. */
interface WhatsAppGateway
{
    /** @throws WhatsAppException */
    public function sendText(WhatsappNumber $from, string $toE164, string $body): string;

    /**
     * @param  list<string>  $values
     *
     * @throws WhatsAppException
     */
    public function sendTemplate(WhatsappNumber $from, string $toE164, MessageTemplate $template, array $values): string;
}
