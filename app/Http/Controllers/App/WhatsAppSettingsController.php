<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\MessageTemplate;
use App\Models\SecurityEvent;
use App\Models\WhatsappNumber;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Números e templates do WhatsApp.
 * - Números: só o dono (S-40), com senha reconfirmada. O token é só de escrita (S-37).
 * - Templates: dono e gestor. A aprovação é da Meta; aqui só se registra o status.
 */
class WhatsAppSettingsController extends Controller
{
    public function index(): View
    {
        return view('app.settings.whatsapp', [
            'numbers' => WhatsappNumber::orderByDesc('is_default')->orderBy('id')->get(),
            'templates' => MessageTemplate::orderBy('name')->get(),
            'isOwner' => app(\App\Support\Tenancy\CurrentTenant::class)->membership()->hasRole(\App\Enums\Role::Owner),
            'driver' => config('services.whatsapp.driver'),
            'hasSecret' => filled(config('services.whatsapp.app_secret')),
            'webhookUrl' => route('webhooks.whatsapp.receive', app(\App\Support\Tenancy\CurrentTenant::class)->get()->uuid),
        ]);
    }

    public function storeNumber(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'display_phone' => ['required', 'string', 'max:20'],
            'phone_number_id' => ['required', 'regex:/^\d{5,32}$/', Rule::unique('whatsapp_numbers', 'phone_number_id')],
            'waba_id' => ['nullable', 'regex:/^\d{5,32}$/'],
            'access_token' => ['required', 'string', 'min:20', 'max:1000'],
        ], [
            'phone_number_id.unique' => 'Este número já está conectado a uma imobiliária.',
        ]);

        $number = DB::transaction(function () use ($data) {
            $number = new WhatsappNumber;
            $number->display_phone = Phone::normalize($data['display_phone']) ?? $data['display_phone'];
            $number->phone_number_id = $data['phone_number_id'];
            $number->waba_id = $data['waba_id'] ?? null;
            $number->access_token = $data['access_token'];
            $number->is_default = ! WhatsappNumber::where('is_default', true)->exists();
            $number->save();

            return $number;
        });

        SecurityEvent::record('whatsapp.number_connected', null, ['number' => $number->uuid]);

        return back()->with('status', 'Número conectado. Use o token de verificação abaixo no painel da Meta.')
            ->with('verify_token', $number->webhook_verify_token);
    }

    public function destroyNumber(WhatsappNumber $number): RedirectResponse
    {
        // O token sai junto com o número; o histórico de conversas fica (cascade só se apagar o tenant).
        if (\App\Models\Conversation::where('whatsapp_number_id', $number->id)->exists()) {
            $number->status = 'disconnected';
            $number->access_token = null;
            $number->save();
        } else {
            $number->delete();
        }

        SecurityEvent::record('whatsapp.number_disconnected', null, ['number' => $number->uuid]);

        return back()->with('status', 'Número desconectado e token apagado.');
    }

    public function storeTemplate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'regex:/^[a-z0-9_]{1,64}$/', Rule::unique('message_templates', 'name')->where('tenant_id', app(\App\Support\Tenancy\CurrentTenant::class)->id())],
            'category' => ['required', Rule::in(array_keys(MessageTemplate::CATEGORIES))],
            'body' => ['required', 'string', 'max:1024'],
        ], ['name.regex' => 'Use só letras minúsculas, números e _ (como na Meta).']);

        preg_match_all('/\{\{(\d+)\}\}/', $data['body'], $m);

        $template = new MessageTemplate;
        $template->name = $data['name'];
        $template->category = $data['category'];
        $template->body = $data['body'];
        $template->variables = $m[1] ? max(array_map('intval', $m[1])) : 0;
        $template->approval_status = 'pending';
        $template->save();

        return back()->with('status', 'Template registrado. Envie para aprovação no painel da Meta e marque aqui quando aprovar.');
    }

    public function updateTemplate(Request $request, MessageTemplate $template): RedirectResponse
    {
        $data = $request->validate(['approval_status' => ['required', Rule::in(array_keys(MessageTemplate::STATUSES))]]);

        $template->approval_status = $data['approval_status'];
        $template->save();

        return back()->with('status', 'Situação do template atualizada.');
    }

    public function destroyTemplate(MessageTemplate $template): RedirectResponse
    {
        $template->delete();

        return back()->with('status', 'Template removido.');
    }
}
