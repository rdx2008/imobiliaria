<?php

namespace App\Actions;

use App\Jobs\SendAgentAlert;
use App\Models\AgentAlert;
use App\Models\Lead;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Str;

/**
 * Avisa o corretor que recebeu um lead: no sino do painel na hora e, em
 * segundo plano, por e-mail e WhatsApp conforme as preferências dele.
 *
 * Minimização: o aviso leva só o primeiro nome do contato e o link do lead.
 * Telefone, e-mail e documento do contato nunca saem do sistema por aqui.
 */
class AgentAlerts
{
    public const TEMPLATE = 'novo_lead_corretor';

    public function __construct(private CurrentTenant $tenant) {}

    public function leadAssigned(Lead $lead, int $userId, string $kind = 'assigned'): AgentAlert
    {
        $lead->loadMissing('person:id,name');
        $first = Str::of((string) $lead->person?->name)->trim()->explode(' ')->first() ?: 'Contato';
        $minutes = $lead->first_response_due_at ? max(1, (int) ceil(now()->diffInMinutes($lead->first_response_due_at))) : null;

        $alert = new AgentAlert;
        $alert->user_id = $userId;
        $alert->lead_id = $lead->id;
        $alert->kind = $kind;
        $alert->title = $kind === 'handoff' ? "A IA passou {$first} para você" : "Novo lead: {$first}";
        $alert->body = $minutes ? "Responda em até {$minutes} min para não perder o lead." : 'Abra o lead para ver os detalhes.';
        $alert->save();

        SendAgentAlert::dispatch($this->tenant->id(), $alert->id)->afterCommit();

        return $alert;
    }

    /** Marca como lidos os avisos do usuário (todos, ou só os de um lead). */
    public function markRead(int $userId, ?int $leadId = null): void
    {
        AgentAlert::where('user_id', $userId)->whereNull('read_at')
            ->when($leadId, fn ($q) => $q->where('lead_id', $leadId))
            ->update(['read_at' => now()]);
    }
}
