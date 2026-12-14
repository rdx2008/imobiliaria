<?php

namespace App\Jobs;

use App\Actions\AgentAlerts;
use App\Models\AgentAlert;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\WhatsappNumber;
use App\Notifications\LeadAssignedNotification;
use App\Support\Phone;
use App\Support\Tenancy\CurrentTenant;
use App\Support\WhatsApp\WhatsAppException;
use App\Support\WhatsApp\WhatsAppGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Entrega o aviso fora do painel (e-mail e WhatsApp). Uma falha num canal não
 * impede o outro e nunca derruba a atribuição do lead.
 */
class SendAgentAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(public int $tenantId, public int $alertId) {}

    public function handle(CurrentTenant $context, WhatsAppGateway $gateway): void
    {
        $tenant = Tenant::find($this->tenantId);

        if (! $tenant) {
            return;
        }

        $context->runAs($tenant, function () use ($tenant, $gateway) {
            $alert = AgentAlert::with(['user', 'lead'])->find($this->alertId);

            // Só para quem ainda é membro ativo, e só uma vez.
            if (! $alert || $alert->channels !== null || ! $alert->lead || ! $alert->user?->is_active
                || ! TenantUser::where('user_id', $alert->user_id)->where('is_active', true)->exists()) {
                return;
            }

            // Lead já foi para outra pessoa: o aviso perdeu o sentido.
            if ($alert->lead->assigned_user_id !== $alert->user_id) {
                $alert->channels = [];
                $alert->save();

                return;
            }

            $user = $alert->user;
            $url = route('app.leads.show', $alert->lead);
            $sent = [];

            if ($user->alert_email) {
                try {
                    $user->notify(new LeadAssignedNotification($alert, $tenant->name, $url));
                    $sent[] = 'email';
                } catch (\Throwable $e) {
                    Log::warning('Aviso de lead por e-mail falhou', ['error' => class_basename($e)]);
                }
            }

            $phone = $user->alert_whatsapp ? Phone::normalize($user->phone) : null;
            $number = $phone ? WhatsappNumber::where('status', 'active')->orderByDesc('is_default')->first() : null;
            // Fora da janela de 24 h a Meta só aceita template aprovado.
            $template = $number ? MessageTemplate::where('name', AgentAlerts::TEMPLATE)->where('approval_status', 'approved')->first() : null;

            if ($template) {
                try {
                    $gateway->sendTemplate($number, $phone, $template, [
                        Str::of($user->name)->explode(' ')->first(),
                        $alert->title,
                        $url,
                    ]);
                    $sent[] = 'whatsapp';
                } catch (WhatsAppException $e) {
                    Log::warning('Aviso de lead por WhatsApp falhou', ['error' => $e->getMessage()]);
                }
            }

            $alert->channels = $sent;
            $alert->save();
        });
    }
}
