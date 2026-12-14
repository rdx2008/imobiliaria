<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;
use App\Support\WhatsApp\WhatsAppException;
use App\Support\WhatsApp\WhatsAppGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Envia uma mensagem já gravada como "queued". Roda no contexto da imobiliária. */
class SendWhatsAppMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param  list<string>  $values  variáveis do template */
    public function __construct(public int $tenantId, public int $messageId, public array $values = [])
    {
        $this->onQueue('whatsapp');
    }

    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(CurrentTenant $context, WhatsAppGateway $gateway): void
    {
        $context->runAs(Tenant::findOrFail($this->tenantId), function () use ($gateway) {
            $message = Message::with('conversation.number')->find($this->messageId);

            if (! $message || $message->status !== 'queued') {
                return;
            }

            $conversation = $message->conversation;

            try {
                if ($message->type === 'template') {
                    $template = MessageTemplate::where('name', $message->template_name)
                        ->where('approval_status', 'approved')->firstOrFail();
                    $wamid = $gateway->sendTemplate($conversation->number, $conversation->contact_phone, $template, $this->values);
                } else {
                    $wamid = $gateway->sendText($conversation->number, $conversation->contact_phone, (string) $message->body);
                }
            } catch (WhatsAppException $e) {
                $message->status = 'failed';
                $message->error = ['message' => $e->getMessage()] + $e->detail;
                $message->save();

                return;
            }

            $message->external_id = $wamid;
            $message->status = 'sent';
            $message->sent_at = now();
            $message->save();
        });
    }
}
