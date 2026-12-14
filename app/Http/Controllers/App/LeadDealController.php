<?php

namespace App\Http\Controllers\App;

use App\Actions\LeadWorkflow;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Property;
use App\Models\Proposal;
use App\Models\Visit;
use App\Support\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Visitas e propostas de um lead. Rotas com scopeBindings: a visita ou a proposta
 * precisa pertencer ao lead da URL; o lead passa pela LeadPolicy.
 */
class LeadDealController extends Controller
{
    public function __construct(private CurrentTenant $context, private LeadWorkflow $workflow) {}

    public function storeVisit(Request $request, Lead $lead): RedirectResponse
    {
        Gate::authorize('update', $lead);

        $v = $request->validate([
            'property' => ['required', 'uuid'],
            'scheduled_at' => ['required', 'date', 'after:now', 'before:+1 year'],
            'duration_min' => ['required', 'integer', Rule::in([30, 45, 60, 90, 120])],
        ], ['scheduled_at.after' => 'A visita precisa ser no futuro.']);

        $this->workflow->scheduleVisit(
            $lead,
            $this->findProperty($v['property']),
            Carbon::parse($v['scheduled_at']),
            (int) $v['duration_min'],
            $this->context->membership(),
        );

        return back()->with('status', 'Visita agendada.');
    }

    public function updateVisit(Request $request, Lead $lead, Visit $visit): RedirectResponse
    {
        Gate::authorize('update', $lead);

        $v = $request->validate([
            'status' => ['required', Rule::in(['confirmed', 'done', 'no_show', 'cancelled'])],
            'feedback' => ['nullable', 'string', 'max:2000'],
            'feedback_rating' => ['nullable', 'integer', 'between:1,5'],
        ]);

        $this->workflow->updateVisit($lead, $visit, $v['status'], $v['feedback'] ?? null, isset($v['feedback_rating']) ? (int) $v['feedback_rating'] : null, $this->context->membership());

        return back()->with('status', 'Visita atualizada.');
    }

    /** Reenvia o pedido de confirmação pelo WhatsApp. */
    public function requestVisitConfirmation(Lead $lead, Visit $visit, \App\Actions\VisitConfirmations $confirmations): RedirectResponse
    {
        Gate::authorize('update', $lead);

        if ($reason = $confirmations->blocker($visit)) {
            throw ValidationException::withMessages(['visit' => $reason]);
        }

        $confirmations->request($visit);

        return back()->with('status', 'Pedido de confirmação enviado pelo WhatsApp.');
    }

    public function storeProposal(Request $request, Lead $lead): RedirectResponse
    {
        Gate::authorize('update', $lead);

        $v = $request->validate([
            'property' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['sale', 'rent'])],
            'amount' => ['required', 'string', 'max:20', 'regex:'.Money::INPUT_REGEX],
            'conditions' => ['nullable', 'string', 'max:3000'],
            'valid_until' => ['nullable', 'date', 'after_or_equal:today'],
            'parent' => ['nullable', 'uuid'],
        ]);

        $amount = Money::toCents($v['amount']);

        if (! $amount) {
            throw ValidationException::withMessages(['amount' => 'Informe o valor da proposta.']);
        }

        $parent = null;

        if (! empty($v['parent'])) {
            $parent = Proposal::where('uuid', $v['parent'])->where('lead_id', $lead->id)->first()
                ?? throw ValidationException::withMessages(['parent' => 'Proposta original não encontrada neste lead.']);
        }

        $this->workflow->createProposal(
            $lead,
            $this->findProperty($v['property']),
            $v['kind'],
            $amount,
            $v['conditions'] ?? null,
            $v['valid_until'] ?? null,
            $parent,
            $this->context->membership(),
        );

        return back()->with('status', 'Proposta registrada.');
    }

    public function updateProposal(Request $request, Lead $lead, Proposal $proposal): RedirectResponse
    {
        Gate::authorize('update', $lead);

        $action = $request->validate(['action' => ['required', Rule::in(array_keys(Proposal::ACTIONS))]])['action'];

        $updated = $this->workflow->decideProposal($lead, $proposal, $action, $this->context->membership());

        return back()->with('status', $updated->status === 'accepted'
            ? 'Proposta aceita. O lead foi marcado como ganho e o imóvel reservado.'
            : 'Proposta atualizada.');
    }

    private function findProperty(string $uuid): Property
    {
        return Property::where('uuid', $uuid)->first()
            ?? throw ValidationException::withMessages(['property' => 'Imóvel não encontrado.']);
    }
}
