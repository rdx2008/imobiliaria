<?php

namespace App\Actions;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\LeadDistributionRule;
use App\Models\LeadEvent;
use App\Models\LostReason;
use App\Models\Person;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Property;
use App\Models\Proposal;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Visit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regras do ciclo do lead. Toda operação:
 * - roda em transação com lock na linha do lead;
 * - recebe objetos JÁ resolvidos dentro do tenant (controller + policy);
 * - grava o evento correspondente na linha do tempo (imutável).
 */
class LeadWorkflow
{
    /**
     * @param  array{name?: string, phone?: ?string, email?: ?string}  $newPerson
     */
    public function create(
        TenantUser $actor,
        ?Person $person,
        array $newPerson,
        Pipeline $pipeline,
        ?int $sourceId,
        ?Property $property,
        string $temperature,
        ?TenantUser $assignee,
        ?string $note,
        bool $distribute = false,
    ): Lead {
        return DB::transaction(function () use ($actor, $person, $newPerson, $pipeline, $sourceId, $property, $temperature, $assignee, $note, $distribute) {
            $person ??= $this->findOrCreatePerson($actor, $newPerson);

            // Corretor não pode abrir lead para contato que já está com outro corretor.
            if ($actor->hasRole(Role::Agent)) {
                $taken = Lead::where('person_id', $person->id)
                    ->whereIn('status', LeadStatus::openValues())
                    ->whereNotNull('assigned_user_id')
                    ->where('assigned_user_id', '!=', $actor->user_id)
                    ->exists();

                if ($taken) {
                    throw ValidationException::withMessages([
                        'phone' => 'Este contato já está em atendimento por outro corretor. Fale com a gestão.',
                    ]);
                }
            }

            $stage = $pipeline->firstOpenStage();
            $assignee ??= $actor->hasRole(Role::Agent) ? $actor : null;

            $lead = new Lead;
            $lead->person_id = $person->id;
            $lead->pipeline_id = $pipeline->id;
            $lead->stage_id = $stage->id;
            $lead->source_id = $sourceId;
            $lead->property_id = $property?->id;
            $lead->temperature = $temperature;
            $lead->status = LeadStatus::New;
            $lead->stage_changed_at = now();
            $lead->last_activity_at = now();
            $lead->created_by_user_id = $actor->user_id;
            $lead->save();

            LeadEvent::record($lead, LeadEventType::Created, $actor->user_id, array_filter([
                'source_id' => $sourceId,
                'property' => $property?->code,
            ]));

            if ($assignee) {
                $this->applyAssignment($lead, $assignee, $actor->user_id, LeadEventType::Assigned);
            } elseif ($distribute) {
                $this->distributeLocked($lead, []);
            }

            if ($note) {
                LeadEvent::record($lead, LeadEventType::Note, $actor->user_id, ['body' => $note]);
            }

            return $lead;
        });
    }

    /**
     * Lead aberto por mensagem de WhatsApp de um contato sem lead em aberto.
     * Sem usuário no comando: passa pela roleta. Com a IA ligada, o lead fica
     * "com a IA" e a roleta já escolhe o responsável, sem prazo correndo.
     */
    public function createFromChannel(Person $person, Pipeline $pipeline, ?int $sourceId, bool $aiHandling): Lead
    {
        return DB::transaction(function () use ($person, $pipeline, $sourceId, $aiHandling) {
            $lead = new Lead;
            $lead->person_id = $person->id;
            $lead->pipeline_id = $pipeline->id;
            $lead->stage_id = $pipeline->firstOpenStage()->id;
            $lead->source_id = $sourceId;
            $lead->temperature = 'warm';
            $lead->status = $aiHandling ? LeadStatus::AiHandling : LeadStatus::New;
            $lead->ai_handled = $aiHandling;
            $lead->stage_changed_at = now();
            $lead->last_activity_at = now();
            $lead->save();

            LeadEvent::record($lead, LeadEventType::Created, null, array_filter([
                'source_id' => $sourceId,
                'channel' => 'whatsapp',
            ]));

            $this->distributeLocked($lead, []);

            return $lead;
        });
    }

    /**
     * A IA passa o atendimento: grava o resumo e começa a contar o prazo do
     * corretor. Sem responsável, tenta a roleta; sem ninguém, fica "sem responsável".
     */
    public function handoffFromAi(Lead $lead, ?string $summary, string $reason): Lead
    {
        return $this->locked($lead, function (Lead $lead) use ($summary, $reason) {
            if ($summary !== null) {
                $lead->ai_summary = $summary;
            }

            LeadEvent::record($lead, LeadEventType::AiHandoff, null, ['reason' => $reason]);

            if ($lead->status !== LeadStatus::AiHandling) {
                $lead->save();

                return $lead;
            }

            if ($lead->assigned_user_id) {
                $minutes = $lead->rule_id
                    ? (LeadDistributionRule::whereKey($lead->rule_id)->value('sla_minutes') ?? LeadDistributor::DEFAULT_SLA_MINUTES)
                    : LeadDistributor::DEFAULT_SLA_MINUTES;

                $lead->status = $lead->first_responded_at ? LeadStatus::InContact : LeadStatus::Assigned;
                $lead->first_response_due_at = $lead->first_responded_at ? null : now()->addMinutes($minutes);
                $lead->save();

                LeadAssignment::where('lead_id', $lead->id)->whereNull('released_at')
                    ->update(['due_at' => $lead->first_response_due_at]);

                app(AgentAlerts::class)->leadAssigned($lead, $lead->assigned_user_id, 'handoff');
            } else {
                $lead->status = LeadStatus::New;
                $lead->save();
                $this->distributeLocked($lead, []);
            }

            return $lead;
        });
    }

    public function assign(Lead $lead, TenantUser $assignee, TenantUser $actor): Lead
    {
        return $this->locked($lead, function (Lead $lead) use ($assignee, $actor) {
            if ($lead->assigned_user_id === $assignee->user_id) {
                return $lead;
            }

            $this->applyAssignment($lead, $assignee, $actor->user_id, $lead->assigned_user_id ? LeadEventType::Reassigned : LeadEventType::Assigned, releaseReason: 'transfer');

            return $lead;
        });
    }

    /** Roleta sob demanda (gestão): sorteia entre os elegíveis, exceto o responsável atual. */
    public function distribute(Lead $lead): Lead
    {
        return $this->locked($lead, function (Lead $lead) {
            $this->assertOpen($lead);
            $this->distributeLocked($lead, array_filter([$lead->assigned_user_id]));

            return $lead;
        });
    }

    /**
     * SLA estourado: libera o responsável e redistribui excluindo todos que já
     * tiveram o lead. Sem ninguém disponível, o lead volta para "sem responsável".
     * Revalida as condições dentro do lock: um contato registrado no último
     * instante impede a redistribuição.
     */
    public function handleSlaBreach(Lead $lead): ?Lead
    {
        return DB::transaction(function () use ($lead) {
            $lead = Lead::with(['stage', 'pipeline'])->whereKey($lead->getKey())->lockForUpdate()->first();

            if (! $lead
                || $lead->status !== LeadStatus::Assigned
                || $lead->first_responded_at !== null
                || $lead->first_response_due_at === null
                || $lead->first_response_due_at->isFuture()) {
                return null;
            }

            $breached = $lead->assigned_user_id;
            $lead->sla_breaches++;

            LeadEvent::record($lead, LeadEventType::SlaBreached, null, [
                'from_user_id' => $breached,
                'due' => $lead->first_response_due_at->format('d/m H:i'),
            ]);

            $this->closeOpenAssignment($lead, 'sla_breach');

            $previous = LeadAssignment::where('lead_id', $lead->id)->pluck('user_id')->unique()->all();

            if (! $this->distributeLocked($lead, $previous, LeadEventType::Reassigned)) {
                $lead->assigned_user_id = null;
                $lead->assigned_at = null;
                $lead->first_response_due_at = null;
                $lead->status = LeadStatus::New;
                $lead->save();

                LeadEvent::record($lead, LeadEventType::Unassigned, null, ['reason' => 'Ninguém disponível na roleta']);
            }

            return $lead;
        });
    }

    /** @return bool true se alguém recebeu o lead */
    private function distributeLocked(Lead $lead, array $excludeUserIds, LeadEventType $event = LeadEventType::Assigned): bool
    {
        // Serializa a roleta por imobiliária: duas entradas simultâneas não caem no mesmo "próximo".
        Tenant::whereKey($lead->tenant_id)->lockForUpdate()->first();

        $choice = app(LeadDistributor::class)->pick($lead, $excludeUserIds);

        if (! $choice['member']) {
            return false;
        }

        $this->applyAssignment($lead, $choice['member'], null, $lead->assigned_user_id ? LeadEventType::Reassigned : $event,
            rule: $choice['rule'], slaMinutes: $choice['sla_minutes'], releaseReason: 'manual');

        return true;
    }

    public function moveToStage(Lead $lead, PipelineStage $stage, TenantUser $actor): Lead
    {
        return $this->locked($lead, function (Lead $lead) use ($stage, $actor) {
            $this->assertOpen($lead);

            if ($stage->pipeline_id !== $lead->pipeline_id) {
                throw ValidationException::withMessages(['stage' => 'Etapa de outro funil.']);
            }

            if ($stage->is_lost) {
                throw ValidationException::withMessages(['stage' => 'Para marcar como perdido, informe o motivo.']);
            }

            if ($stage->id === $lead->stage_id) {
                return $lead;
            }

            $from = $lead->stage;
            $lead->stage_id = $stage->id;
            $lead->stage_changed_at = now();
            $lead->last_activity_at = now();

            LeadEvent::record($lead, LeadEventType::StageChanged, $actor->user_id, ['from' => $from?->name, 'to' => $stage->name]);

            if ($stage->is_won) {
                $lead->status = LeadStatus::Won;
                $lead->won_at = now();
                $this->closeOpenAssignment($lead, 'won');
                LeadEvent::record($lead, LeadEventType::Won, $actor->user_id);
            }

            $lead->save();

            return $lead;
        });
    }

    public function lose(Lead $lead, LostReason $reason, ?string $note, TenantUser $actor): Lead
    {
        return $this->locked($lead, function (Lead $lead) use ($reason, $note, $actor) {
            $this->assertOpen($lead);

            $lostStage = PipelineStage::where('pipeline_id', $lead->pipeline_id)->where('is_lost', true)->firstOrFail();

            $lead->status = LeadStatus::Lost;
            $lead->stage_id = $lostStage->id;
            $lead->stage_changed_at = now();
            $lead->lost_reason_id = $reason->id;
            $lead->lost_note = $note;
            $lead->lost_at = now();
            $this->closeOpenAssignment($lead, 'lost');
            $lead->last_activity_at = now();
            $lead->save();

            LeadEvent::record($lead, LeadEventType::Lost, $actor->user_id, ['reason' => $reason->name, 'note' => $note]);

            return $lead;
        });
    }

    public function reopen(Lead $lead, TenantUser $actor): Lead
    {
        return $this->locked($lead, function (Lead $lead) use ($actor) {
            if ($lead->status->isOpen()) {
                throw ValidationException::withMessages(['lead' => 'Este lead já está aberto.']);
            }

            $stage = $lead->pipeline->stages()->where('is_won', false)->where('is_lost', false)->skip(1)->first()
                ?? $lead->pipeline->firstOpenStage();

            $lead->status = $lead->assigned_user_id
                ? ($lead->first_responded_at ? LeadStatus::InContact : LeadStatus::Assigned)
                : LeadStatus::New;
            $lead->stage_id = $stage->id;
            $lead->stage_changed_at = now();
            $lead->lost_reason_id = null;
            $lead->lost_note = null;
            $lead->lost_at = null;
            $lead->won_at = null;
            $lead->last_activity_at = now();

            // Reaberto sem primeiro contato: novo prazo, para a roleta não tirar o lead na hora.
            if ($lead->status === LeadStatus::Assigned) {
                $lead->first_response_due_at = now()->addMinutes(($stage->sla_hours ?? 2) * 60);
            }

            $lead->save();

            LeadEvent::record($lead, LeadEventType::Reopened, $actor->user_id);

            return $lead;
        });
    }

    public function interact(Lead $lead, LeadEventType $type, string $body, TenantUser $actor): Lead
    {
        if (! in_array($type, LeadEventType::manual(), true)) {
            throw ValidationException::withMessages(['type' => 'Tipo de registro inválido.']);
        }

        return $this->locked($lead, function (Lead $lead) use ($type, $body, $actor) {
            LeadEvent::record($lead, $type, $actor->user_id, ['body' => $body]);

            // Primeira resposta: só conta contato feito pelo responsável pelo lead.
            if ($type->isContact() && $lead->first_responded_at === null && $lead->assigned_user_id === $actor->user_id) {
                $lead->first_responded_at = now();
                LeadAssignment::where('lead_id', $lead->id)->where('user_id', $actor->user_id)
                    ->whereNull('released_at')->update(['responded_at' => now()]);

                if (in_array($lead->status, [LeadStatus::Assigned, LeadStatus::AiHandling], true)) {
                    $lead->status = LeadStatus::InContact;
                }
            }

            $lead->last_activity_at = now();
            $lead->save();

            return $lead;
        });
    }

    public function scheduleVisit(Lead $lead, Property $property, CarbonInterface $at, int $duration, TenantUser $actor): Visit
    {
        return $this->locked($lead, function (Lead $lead) use ($property, $at, $duration, $actor) {
            $this->assertOpen($lead);

            $userId = $lead->assigned_user_id ?? $actor->user_id;
            $end = $at->copy()->addMinutes($duration);

            // Mesmo corretor não pode ter duas visitas sobrepostas.
            $conflict = Visit::where('user_id', $userId)
                ->whereIn('status', ['scheduled', 'confirmed'])
                ->where('scheduled_at', '<', $end)
                ->lockForUpdate()
                ->get()
                ->first(fn (Visit $v) => $v->scheduled_at->copy()->addMinutes($v->duration_min)->gt($at));

            if ($conflict) {
                throw ValidationException::withMessages([
                    'scheduled_at' => 'Já existe uma visita às '.$conflict->scheduled_at->format('H:i').' nesse horário.',
                ]);
            }

            $visit = new Visit;
            $visit->lead_id = $lead->id;
            $visit->property_id = $property->id;
            $visit->user_id = $userId;
            $visit->scheduled_at = $at;
            $visit->duration_min = $duration;
            $visit->created_by_user_id = $actor->user_id;
            $visit->save();

            LeadEvent::record($lead, LeadEventType::VisitScheduled, $actor->user_id, [
                'property' => $property->code,
                'at' => $at->format('d/m/Y H:i'),
            ]);

            $lead->last_activity_at = now();
            $lead->save();

            \App\Jobs\RequestVisitConfirmation::dispatch($visit->tenant_id, $visit->id)->afterCommit();

            return $visit;
        });
    }

    public function updateVisit(Lead $lead, Visit $visit, string $status, ?string $feedback, ?int $rating, TenantUser $actor): Visit
    {
        return $this->locked($lead, function (Lead $lead) use ($visit, $status, $feedback, $rating, $actor) {
            $visit = Visit::with("property")->whereKey($visit->getKey())->where("lead_id", $lead->id)->lockForUpdate()->firstOrFail();

            if (! in_array($status, Visit::TRANSITIONS[$visit->status] ?? [], true)) {
                throw ValidationException::withMessages(['status' => 'Esta visita já foi encerrada ou a mudança não é permitida.']);
            }

            $visit->status = $status;

            if ($status === 'confirmed') {
                $visit->confirmed_at = now();
                $visit->confirmed_via = 'user';
            }

            $visit->feedback = $feedback;
            $visit->feedback_rating = $rating;
            $visit->save();

            LeadEvent::record($lead, LeadEventType::VisitUpdated, $actor->user_id, [
                'property' => $visit->property->code,
                'status' => $visit->statusLabel(),
                'feedback' => $feedback,
            ]);

            $lead->last_activity_at = now();
            $lead->save();

            return $visit;
        });
    }

    public function createProposal(Lead $lead, Property $property, string $kind, int $amountCents, ?string $conditions, ?string $validUntil, ?Proposal $parent, TenantUser $actor): Proposal
    {
        return $this->locked($lead, function (Lead $lead) use ($property, $kind, $amountCents, $conditions, $validUntil, $parent, $actor) {
            $this->assertOpen($lead);

            if ($parent && ($parent->lead_id !== $lead->id || $parent->status !== 'countered')) {
                throw ValidationException::withMessages(['parent' => 'A proposta original precisa estar marcada como contraproposta.']);
            }

            $proposal = new Proposal;
            $proposal->lead_id = $lead->id;
            $proposal->property_id = $property->id;
            $proposal->kind = $kind;
            $proposal->amount_cents = $amountCents;
            $proposal->conditions = $conditions;
            $proposal->valid_until = $validUntil;
            $proposal->parent_proposal_id = $parent?->id;
            $proposal->created_by_user_id = $actor->user_id;
            $proposal->save();

            LeadEvent::record($lead, LeadEventType::Proposal, $actor->user_id, [
                'property' => $property->code,
                'amount_cents' => $amountCents,
                'kind' => $kind,
            ]);

            $lead->last_activity_at = now();
            $lead->save();

            return $proposal;
        });
    }

    public function decideProposal(Lead $lead, Proposal $proposal, string $action, TenantUser $actor): Proposal
    {
        $definition = Proposal::ACTIONS[$action] ?? null;

        if (! $definition) {
            throw ValidationException::withMessages(['action' => 'Ação inválida.']);
        }

        return $this->locked($lead, function (Lead $lead) use ($proposal, $action, $definition, $actor) {
            $proposal = Proposal::with("property")->whereKey($proposal->getKey())->where("lead_id", $lead->id)->lockForUpdate()->firstOrFail();

            if (! in_array($proposal->status, $definition[0], true)) {
                throw ValidationException::withMessages(['action' => 'Não é possível alterar uma proposta '.mb_strtolower($proposal->statusLabel()).'.']);
            }

            if ($action === 'accept') {
                $this->assertOpen($lead);
            }

            $proposal->status = $definition[1];
            $proposal->decided_at = in_array($action, ['accept', 'reject', 'counter', 'expire'], true) ? now() : null;
            $proposal->save();

            LeadEvent::record($lead, LeadEventType::ProposalUpdated, $actor->user_id, [
                'property' => $proposal->property->code,
                'status' => $proposal->statusLabel(),
            ]);

            if ($action === 'accept') {
                $this->win($lead, $proposal, $actor);
            }

            $lead->last_activity_at = now();
            $lead->save();

            return $proposal;
        });
    }

    /** Proposta aceita: lead ganho e imóvel reservado (se estava disponível). */
    private function win(Lead $lead, Proposal $proposal, TenantUser $actor): void
    {
        $wonStage = PipelineStage::where('pipeline_id', $lead->pipeline_id)->where('is_won', true)->firstOrFail();

        $lead->status = LeadStatus::Won;
        $lead->stage_id = $wonStage->id;
        $lead->stage_changed_at = now();
        $lead->won_at = now();
        $this->closeOpenAssignment($lead, 'won');

        LeadEvent::record($lead, LeadEventType::Won, $actor->user_id, ['proposal' => $proposal->uuid]);

        $property = Property::whereKey($proposal->property_id)->lockForUpdate()->first();

        if ($property && $property->status === PropertyStatus::Available) {
            $property->status = PropertyStatus::Reserved;
            $property->status_changed_at = now();
            $property->save();
        }

        app(DealWorkflow::class)->openFromProposal($lead, $proposal);
    }

    private function applyAssignment(
        Lead $lead,
        TenantUser $assignee,
        ?int $actorUserId,
        LeadEventType $event,
        ?LeadDistributionRule $rule = null,
        ?int $slaMinutes = null,
        string $releaseReason = 'manual',
    ): void {
        $previous = $lead->assigned_user_id;
        $lead->loadMissing('stage');
        $assignee->loadMissing('user');

        $this->closeOpenAssignment($lead, $releaseReason);

        $lead->assigned_user_id = $assignee->user_id;
        $lead->assigned_at = now();
        $lead->rule_id = $rule?->id;

        if ($lead->status === LeadStatus::AiHandling) {
            // A IA está atendendo: o prazo do corretor só começa na passagem (handoff).
            $lead->first_response_due_at = null;
        } elseif ($lead->first_responded_at === null) {
            $minutes = $slaMinutes ?? (($lead->stage?->sla_hours ?? 2) * 60);
            $lead->first_response_due_at = now()->addMinutes($minutes);

            if (in_array($lead->status, [LeadStatus::New, LeadStatus::Assigned], true)) {
                $lead->status = LeadStatus::Assigned;
            }
        }

        $lead->last_activity_at = now();
        $lead->save();

        $assignment = new LeadAssignment;
        $assignment->lead_id = $lead->id;
        $assignment->user_id = $assignee->user_id;
        $assignment->rule_id = $rule?->id;
        $assignment->assigned_at = now();
        $assignment->due_at = $lead->first_responded_at ? null : $lead->first_response_due_at;
        $assignment->save();

        LeadEvent::record($lead, $event, $actorUserId, array_filter([
            'from_user_id' => $previous,
            'to_user_id' => $assignee->user_id,
            'to' => $assignee->user->name,
            'rule' => $rule?->name ?? ($actorUserId ? null : 'Rodízio padrão'),
        ]));

        // Avisa quem recebeu. Não avisa enquanto a IA atende (o aviso sai na passagem)
        // nem quem atribuiu o lead a si mesmo.
        if ($lead->status !== LeadStatus::AiHandling && $actorUserId !== $assignee->user_id) {
            app(AgentAlerts::class)->leadAssigned($lead, $assignee->user_id);
        }
    }

    private function closeOpenAssignment(Lead $lead, string $reason): void
    {
        LeadAssignment::where('lead_id', $lead->id)->whereNull('released_at')
            ->update(['released_at' => now(), 'release_reason' => $reason]);
    }

    /** @param  array{name?: string, phone?: ?string, email?: ?string}  $data */
    private function findOrCreatePerson(TenantUser $actor, array $data): Person
    {
        if (! empty($data['phone'])) {
            $existing = Person::where('phone', $data['phone'])->lockForUpdate()->first();

            if ($existing) {
                return $existing;
            }
        }

        $person = new Person([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'kind' => ['prospect'],
            'source' => 'lead',
        ]);
        $person->created_by_user_id = $actor->user_id;
        $person->save();

        return $person;
    }

    private function assertOpen(Lead $lead): void
    {
        if (! $lead->status->isOpen()) {
            throw ValidationException::withMessages(['lead' => 'Este lead está encerrado. Reabra para continuar.']);
        }
    }

    /**
     * @template T
     *
     * @param  callable(Lead): T  $callback
     * @return T
     */
    private function locked(Lead $lead, callable $callback): mixed
    {
        return DB::transaction(function () use ($lead, $callback) {
            $fresh = Lead::with(['stage', 'pipeline'])->whereKey($lead->getKey())->lockForUpdate()->firstOrFail();

            return $callback($fresh);
        });
    }
}
