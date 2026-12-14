<?php

namespace App\Support\WhatsApp;

use App\Models\MessageTemplate;
use App\Models\WhatsappNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp Cloud API da Meta. Só fala com graph.facebook.com; o token vai no
 * cabeçalho e nunca para o log (S-37).
 */
class CloudApiGateway implements WhatsAppGateway
{
    public function sendText(WhatsappNumber $from, string $toE164, string $body): string
    {
        return $this->post($from, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => ltrim($toE164, '+'),
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $body],
        ]);
    }

    public function sendTemplate(WhatsappNumber $from, string $toE164, MessageTemplate $template, array $values): string
    {
        $components = $values === [] ? [] : [[
            'type' => 'body',
            'parameters' => array_map(fn (string $v) => ['type' => 'text', 'text' => $v], $values),
        ]];

        return $this->post($from, [
            'messaging_product' => 'whatsapp',
            'to' => ltrim($toE164, '+'),
            'type' => 'template',
            'template' => [
                'name' => $template->name,
                'language' => ['code' => $template->language],
                'components' => $components,
            ],
        ]);
    }

    /** @param  array<string, mixed>  $payload */
    private function post(WhatsappNumber $from, array $payload): string
    {
        if (! $from->hasToken() || ! preg_match('/^\d{5,32}$/', $from->phone_number_id)) {
            throw new WhatsAppException('Número de WhatsApp sem token ou com identificador inválido.');
        }

        $url = sprintf('https://graph.facebook.com/%s/%s/messages',
            config('services.whatsapp.graph_version'), $from->phone_number_id);

        try {
            $response = Http::withToken($from->access_token)
                ->acceptJson()->connectTimeout(5)->timeout(15)
                ->withoutRedirecting()
                ->post($url, $payload);
        } catch (ConnectionException) {
            throw new WhatsAppException('Sem conexão com o WhatsApp.');
        }

        if ($response->failed()) {
            $error = (array) $response->json('error');
            $detail = ['status' => $response->status(), 'code' => $error['code'] ?? null, 'type' => $error['type'] ?? null];

            if ($response->status() === 401) {
                // Token inválido ou revogado: alerta sem expor o token (S-37).
                Log::warning('WhatsApp recusou o token do número', ['number' => $from->uuid] + $detail);
            }

            throw new WhatsAppException('O WhatsApp recusou a mensagem.', $detail);
        }

        $id = $response->json('messages.0.id');

        if (! is_string($id) || $id === '') {
            throw new WhatsAppException('Resposta inesperada do WhatsApp.', ['status' => $response->status()]);
        }

        return $id;
    }
}
