<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\Tenant;
use App\Models\WhatsappNumber;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Webhook da Meta por imobiliária: /webhooks/whatsapp/{uuid}.
 * Sem sessão, sem cookie, sem CSRF: a autenticação é a assinatura (POST) ou o
 * token de verificação do número (GET de inscrição). Respostas sem detalhes.
 */
class WhatsAppWebhookController extends Controller
{
    /** Inscrição do webhook no painel da Meta (hub.challenge). */
    public function verify(Request $request, string $tenant, CurrentTenant $context): Response
    {
        $model = $this->tenant($tenant);
        $token = (string) $request->query('hub_verify_token', '');
        $challenge = (string) $request->query('hub_challenge', '');

        if (! $model || $request->query('hub_mode') !== 'subscribe' || $token === '' || ! ctype_digit($challenge) || strlen($challenge) > 32) {
            return response('', 403);
        }

        $valid = $context->runAs($model, fn () => WhatsappNumber::pluck('webhook_verify_token')
            ->contains(fn ($expected) => hash_equals((string) $expected, $token)));

        return $valid ? response($challenge, 200)->header('Content-Type', 'text/plain') : response('', 403);
    }

    public function receive(Request $request, string $tenant): Response
    {
        $model = $this->tenant($tenant);

        if (! $model) {
            return response('', 404);
        }

        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || ($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response('', 200); // nada a fazer, mas não pede reenvio
        }

        ProcessWhatsAppWebhook::dispatch($model->id, $payload);

        return response('', 200);
    }

    private function tenant(string $uuid): ?Tenant
    {
        if (! preg_match('/^[0-9a-f-]{36}$/i', $uuid)) {
            return null;
        }

        return Tenant::where('uuid', $uuid)->whereIn('status', Tenant::USABLE_STATUSES)->first();
    }
}
