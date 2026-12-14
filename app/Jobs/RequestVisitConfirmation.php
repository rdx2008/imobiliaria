<?php

namespace App\Jobs;

use App\Actions\VisitConfirmations;
use App\Models\Tenant;
use App\Models\Visit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Pede a confirmação da visita ao interessado, no contexto da imobiliária. */
class RequestVisitConfirmation implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $tenantId, public int $visitId) {}

    public function handle(CurrentTenant $context, VisitConfirmations $confirmations): void
    {
        $tenant = Tenant::find($this->tenantId);

        if (! $tenant) {
            return;
        }

        $context->runAs($tenant, function () use ($confirmations) {
            $visit = Visit::find($this->visitId);

            if ($visit) {
                $confirmations->request($visit);
            }
        });
    }
}
