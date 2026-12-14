<?php

namespace App\Support\WhatsApp;

use App\Models\MessageTemplate;
use App\Models\WhatsappNumber;
use Illuminate\Support\Str;

/**
 * Desenvolvimento: não chama a Meta. A mensagem fica como enviada no sistema.
 * Nada do conteúdo vai para o log (dados pessoais).
 */
class LogGateway implements WhatsAppGateway
{
    public function sendText(WhatsappNumber $from, string $toE164, string $body): string
    {
        return 'local.'.Str::uuid();
    }

    public function sendTemplate(WhatsappNumber $from, string $toE164, MessageTemplate $template, array $values): string
    {
        return 'local.'.Str::uuid();
    }
}
