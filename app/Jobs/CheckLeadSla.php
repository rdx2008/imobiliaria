<?php

namespace App\Jobs;

use App\Actions\LeadWorkflow;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Roda a cada minuto. Para cada imobiliária ativa, dentro do contexto dela (S-04),
 * busca leads atribuídos sem primeiro contato com prazo vencido e redistribui.
 * Um erro em uma imobiliária não interrompe as outras.
 */
class CheckLeadSla implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $uniqueFor = 120;

    public function handle(CurrentTenant $context, LeadWorkflow $workflow): void
    {
        Tenant::whereIn('status', Tenant::USABLE_STATUSES)->select('id', 'uuid', 'status')->chunkById(100, function ($tenants) use ($context, $workflow) {
            foreach ($tenants as $tenant) {
                try {
                    $context->runAs(Tenant::find($tenant->id), function () use ($workflow) {
                        Lead::where('status', LeadStatus::Assigned->value)
                            ->whereNull('first_responded_at')
                            ->where('first_response_due_at', '<', now())
                            ->orderBy('first_response_due_at')
                            ->limit(200)
                            ->get()
                            ->each(fn (Lead $lead) => $workflow->handleSlaBreach($lead));
                    });
                } catch (Throwable $e) {
                    Log::error('Falha ao verificar SLA de leads', ['tenant' => $tenant->uuid, 'error' => $e->getMessage()]);
                }
            }
        });
    }
}
