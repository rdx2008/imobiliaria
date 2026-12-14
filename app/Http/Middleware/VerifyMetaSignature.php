<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * S-35: só aceita webhook assinado pela Meta (X-Hub-Signature-256 = HMAC-SHA256
 * do corpo cru com o segredo do app). Sem segredo configurado, recusa tudo.
 */
class VerifyMetaSignature
{
    public const MAX_BYTES = 262144;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.whatsapp.app_secret');
        $raw = $request->getContent();

        if (strlen($raw) > self::MAX_BYTES) {
            return response('', 413);
        }

        $header = (string) $request->header('X-Hub-Signature-256', '');

        if ($secret === '' || ! str_starts_with($header, 'sha256=')
            || ! hash_equals(hash_hmac('sha256', $raw, $secret), substr($header, 7))) {
            Log::warning('Webhook do WhatsApp com assinatura inválida', ['ip' => $request->ip()]);

            return response('', 401);
        }

        return $next($request);
    }
}
