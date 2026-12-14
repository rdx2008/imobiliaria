<?php

use App\Http\Controllers\Webhooks\WhatsAppWebhookController;
use App\Http\Middleware\VerifyMetaSignature;
use Illuminate\Support\Facades\Route;

/*
 * Webhooks de terceiros. FORA do grupo web: sem sessão, sem cookie e sem CSRF.
 * Cada rota tem a própria autenticação e está listada em RouteSecurityTest::WEBHOOKS.
 */

Route::get('/webhooks/whatsapp/{tenant}', [WhatsAppWebhookController::class, 'verify'])
    ->name('webhooks.whatsapp.verify');

Route::post('/webhooks/whatsapp/{tenant}', [WhatsAppWebhookController::class, 'receive'])
    ->middleware(VerifyMetaSignature::class)
    ->name('webhooks.whatsapp.receive');
