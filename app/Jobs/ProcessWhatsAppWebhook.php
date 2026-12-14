<?php

namespace App\Jobs;

use App\Actions\Messaging;
use App\Models\Tenant;
use App\Models\WhatsappNumber;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Processa o corpo do webhook da Meta fora da requisição (resposta 200 imediata).
 *
 * O app da Meta é um só para todas as imobiliárias: uma assinatura válida NÃO
 * prova a imobiliária. Por isso cada mudança só é aceita se o phone_number_id
 * pertencer à imobiliária da URL; o resto é descartado (S-35, isolamento S-01).
 */
class ProcessWhatsAppWebhook implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, mixed>  $payload */
    public function __construct(public int $tenantId, public array $payload)
    {
        $this->onQueue('whatsapp');
    }

    public function handle(CurrentTenant $context, Messaging $messaging): void
    {
        $context->runAs(Tenant::findOrFail($this->tenantId), function () use ($messaging) {
            foreach ((array) ($this->payload['entry'] ?? []) as $entry) {
                foreach ((array) ($entry['changes'] ?? []) as $change) {
                    if (($change['field'] ?? null) !== 'messages' || ! is_array($change['value'] ?? null)) {
                        continue;
                    }

                    $this->handleChange($messaging, $change['value']);
                }
            }
        });
    }

    /** @param  array<string, mixed>  $value */
    private function handleChange(Messaging $messaging, array $value): void
    {
        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        $number = $phoneNumberId === '' ? null : WhatsappNumber::where('phone_number_id', $phoneNumberId)
            ->where('status', 'active')->first();

        if (! $number) {
            Log::warning('Webhook do WhatsApp para número de outra imobiliária ou desconhecido', ['tenant' => $this->tenantId]);

            return;
        }

        $names = [];
        foreach ((array) ($value['contacts'] ?? []) as $contact) {
            if (isset($contact['wa_id'])) {
                $names[(string) $contact['wa_id']] = $contact['profile']['name'] ?? null;
            }
        }

        foreach (array_slice((array) ($value['messages'] ?? []), 0, 50) as $message) {
            if (is_array($message)) {
                $messaging->receive($number, $message, $names[(string) ($message['from'] ?? '')] ?? null);
            }
        }

        foreach (array_slice((array) ($value['statuses'] ?? []), 0, 100) as $status) {
            if (is_array($status) && isset($status['id'], $status['status'])) {
                $messaging->updateStatus((string) $status['id'], (string) $status['status'], $status['errors'] ?? null);
            }
        }
    }
}
