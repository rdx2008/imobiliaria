<?php

namespace Tests\Feature\Security;

use App\Actions\LeadWorkflow;
use App\Enums\LeadEventType;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\LostReason;
use App\Models\Person;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Property;
use App\Models\Proposal;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Visit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class CrmSecurityTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private TenantUser $owner;

    private TenantUser $manager;

    private TenantUser $agent;

    private TenantUser $otherAgent;

    private TenantUser $finance;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->makeTenant();
        $this->owner = $this->addMember($this->tenant, Role::Owner);
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->agent = $this->addMember($this->tenant, Role::Agent);
        $this->otherAgent = $this->addMember($this->tenant, Role::Agent);
        $this->finance = $this->addMember($this->tenant, Role::Finance);
        $this->property = $this->in($this->tenant, function () {
            $property = Property::factory()->make();
            $property->status = 'available';
            $property->save();

            return $property;
        });
    }

    private function in(Tenant $tenant, callable $callback): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant, $callback);
    }

    private function lead(TenantUser $assignee, ?Tenant $tenant = null, array $person = []): Lead
    {
        $tenant ??= $this->tenant;

        return $this->in($tenant, function () use ($assignee, $person) {
            return app(LeadWorkflow::class)->create(
                $assignee,
                null,
                array_merge(['name' => 'Cliente '.fake()->firstName(), 'phone' => '+5511'.fake()->unique()->numerify('9########')], $person),
                Pipeline::where('purpose', 'sale')->firstOrFail(),
                null,
                null,
                'warm',
                $assignee,
                null,
            );
        });
    }

    private function raw(Lead $lead): object
    {
        return DB::table('leads')->where('id', $lead->id)->first();
    }

    private function stage(Lead $lead, string $name): PipelineStage
    {
        return $this->in($this->tenant, fn () => PipelineStage::where('pipeline_id', $lead->pipeline_id)->where('name', $name)->firstOrFail());
    }

    // ------------------------------------------------------------------ provisionamento

    public function test_new_tenant_gets_default_pipelines_sources_and_reasons(): void
    {
        $counts = $this->in($this->tenant, fn () => [Pipeline::count(), PipelineStage::count(), LostReason::count()]);

        $this->assertSame([2, 14, 7], $counts);
        $this->assertSame(0, DB::table('pipelines')->whereNull('tenant_id')->count());
    }

    // ------------------------------------------------------------------ carteira fechada

    public function test_agent_only_sees_own_leads_everywhere(): void
    {
        $mine = $this->lead($this->agent, person: ['name' => 'Cliente Meu']);
        $theirs = $this->lead($this->otherAgent, person: ['name' => 'Cliente do Colega']);

        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);

        $as()->get(route('app.leads.index'))->assertOk()->assertSee('Cliente Meu')->assertDontSee('Cliente do Colega');
        $as()->get(route('app.leads.index', ['view' => 'list']))->assertOk()->assertDontSee('Cliente do Colega');
        $as()->get(route('app.leads.index', ['q' => 'Colega']))->assertDontSee('Cliente do Colega');

        $as()->get(route('app.leads.show', $theirs))->assertNotFound();
        $as()->patch(route('app.leads.update', $theirs), ['temperature' => 'hot'])->assertNotFound();
        $as()->post(route('app.leads.stage', $theirs), ['stage' => $this->stage($theirs, 'Visita')->uuid])->assertNotFound();
        $as()->post(route('app.leads.interact', $theirs), ['type' => 'note', 'body' => 'x'])->assertNotFound();
        $as()->post(route('app.leads.visits.store', $theirs), ['property' => $this->property->uuid, 'scheduled_at' => now()->addDay()->toDateTimeString(), 'duration_min' => 60])->assertNotFound();
        $as()->post(route('app.leads.proposals.store', $theirs), ['property' => $this->property->uuid, 'kind' => 'sale', 'amount' => '100.000,00'])->assertNotFound();

        $as()->get(route('app.leads.show', $mine))->assertOk();

        $this->assertSame(1, DB::table('lead_events')->where('lead_id', $theirs->id)->where('type', 'created')->count());
        $this->assertSame(0, DB::table('visits')->count() + DB::table('proposals')->count());
    }

    public function test_lead_of_another_tenant_is_not_found_even_for_owner(): void
    {
        $other = $this->makeTenant();
        $foreign = $this->lead($this->addMember($other, Role::Owner), $other);

        $as = fn () => $this->actingInTenant($this->owner->user, $this->tenant, passwordConfirmed: true);

        $as()->get(route('app.leads.show', $foreign))->assertNotFound();
        $as()->post(route('app.leads.assign', $foreign), ['assignee' => $this->agent->uuid])->assertNotFound();
        $as()->delete(route('app.leads.destroy', $foreign))->assertNotFound();

        $this->assertNull($this->raw($foreign)->deleted_at);
    }

    public function test_finance_has_no_access_to_crm(): void
    {
        $as = fn () => $this->actingInTenant($this->finance->user, $this->tenant);

        $as()->get(route('app.leads.index'))->assertForbidden();
        $as()->get(route('app.leads.create'))->assertForbidden();
        $as()->get(route('app.agenda.index'))->assertForbidden();
        $as()->post(route('app.tasks.store'), ['title' => 'x', 'type' => 'other', 'due_at' => now()->addDay()->toDateTimeString()])->assertForbidden();
    }

    // ------------------------------------------------------------------ criação e responsável

    public function test_agent_always_owns_the_lead_they_create(): void
    {
        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.leads.store'), [
                'name' => 'Novo Contato', 'phone' => '(11) 95555-1234',
                'pipeline' => $this->in($this->tenant, fn () => Pipeline::where('purpose', 'sale')->value('uuid')),
                'temperature' => 'warm',
                'assignee' => $this->otherAgent->uuid,
                'assigned_user_id' => $this->otherAgent->user_id,
                'status' => 'won',
                'tenant_id' => 999,
            ])->assertRedirect();

        $row = DB::table('leads')->latest('id')->first();

        $this->assertSame($this->agent->user_id, $row->assigned_user_id);
        $this->assertSame('assigned', $row->status);
        $this->assertSame($this->tenant->id, $row->tenant_id);
        $this->assertNotNull($row->first_response_due_at);
    }

    public function test_agent_cannot_take_a_contact_already_served_by_another_agent(): void
    {
        $this->lead($this->otherAgent, person: ['phone' => '+5511955551111']);
        $pipeline = $this->in($this->tenant, fn () => Pipeline::where('purpose', 'sale')->value('uuid'));

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.leads.store'), ['name' => 'Tentativa', 'phone' => '11 95555-1111', 'pipeline' => $pipeline, 'temperature' => 'hot'])
            ->assertSessionHasErrors('phone');

        $this->assertSame(1, DB::table('leads')->count());

        // A gestão pode abrir um segundo lead para o mesmo contato (ex.: outro imóvel).
        $this->actingInTenant($this->manager->user, $this->tenant)
            ->post(route('app.leads.store'), ['name' => 'Gestão', 'phone' => '11 95555-1111', 'pipeline' => $pipeline, 'temperature' => 'hot'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, DB::table('leads')->count());
        $this->assertSame(1, DB::table('people')->where('phone', '+5511955551111')->count());
    }

    public function test_lead_references_must_belong_to_the_same_tenant(): void
    {
        $other = $this->makeTenant();
        [$foreignPipeline, $foreignProperty, $foreignPerson, $foreignSource] = $this->in($other, fn () => [
            Pipeline::value('uuid'),
            Property::factory()->create()->uuid,
            Person::factory()->create()->uuid,
            DB::table('lead_sources')->where('tenant_id', app(CurrentTenant::class)->id())->value('id'),
        ]);
        $pipeline = $this->in($this->tenant, fn () => Pipeline::value('uuid'));
        $base = ['name' => 'Contato', 'phone' => '11 94444-0000', 'pipeline' => $pipeline, 'temperature' => 'warm'];

        $as = fn () => $this->actingInTenant($this->manager->user, $this->tenant);

        $as()->post(route('app.leads.store'), array_merge($base, ['pipeline' => $foreignPipeline]))->assertSessionHasErrors('pipeline');
        $as()->post(route('app.leads.store'), array_merge($base, ['property' => $foreignProperty]))->assertSessionHasErrors('property');
        $as()->post(route('app.leads.store'), array_merge($base, ['person' => $foreignPerson]))->assertSessionHasErrors('person');
        $as()->post(route('app.leads.store'), array_merge($base, ['source' => $foreignSource]))->assertSessionHasErrors('source');

        $this->assertSame(0, DB::table('leads')->count());
    }

    // ------------------------------------------------------------------ transferência

    public function test_only_management_transfers_leads_and_only_to_own_team(): void
    {
        $lead = $this->lead($this->agent);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.leads.assign', $lead), ['assignee' => $this->otherAgent->uuid])
            ->assertForbidden();

        $other = $this->makeTenant();
        $stranger = $this->addMember($other, Role::Agent);

        $this->actingInTenant($this->manager->user, $this->tenant)
            ->post(route('app.leads.assign', $lead), ['assignee' => $stranger->uuid])
            ->assertSessionHasErrors('assignee');

        $this->actingInTenant($this->manager->user, $this->tenant)
            ->post(route('app.leads.assign', $lead), ['assignee' => $this->finance->uuid])
            ->assertSessionHasErrors('assignee');

        $this->assertSame($this->agent->user_id, $this->raw($lead)->assigned_user_id);

        $this->actingInTenant($this->manager->user, $this->tenant)
            ->post(route('app.leads.assign', $lead), ['assignee' => $this->otherAgent->uuid])
            ->assertSessionHasNoErrors();

        $this->assertSame($this->otherAgent->user_id, $this->raw($lead)->assigned_user_id);
        $this->assertSame(1, DB::table('lead_events')->where('lead_id', $lead->id)->where('type', 'reassigned')->count());

        // O corretor anterior perde o acesso na hora.
        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.leads.show', $lead))->assertNotFound();
    }

    // ------------------------------------------------------------------ etapas, perda, ganho

    public function test_stage_must_belong_to_the_lead_pipeline_and_lost_requires_a_reason(): void
    {
        $lead = $this->lead($this->agent);
        $rentStage = $this->in($this->tenant, fn () => PipelineStage::whereHas('pipeline', fn ($q) => $q->where('purpose', 'rent'))->first());
        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);

        $as()->post(route('app.leads.stage', $lead), ['stage' => $rentStage->uuid])->assertSessionHasErrors('stage');
        $as()->post(route('app.leads.stage', $lead), ['stage' => $this->stage($lead, 'Perdido')->uuid])->assertSessionHasErrors('stage');

        $as()->postJson(route('app.leads.stage', $lead), ['stage' => $this->stage($lead, 'Visita')->uuid])
            ->assertOk()->assertJson(['ok' => true]);

        $otherReason = $this->in($this->makeTenant(), fn () => LostReason::value('id'));
        $as()->post(route('app.leads.lose', $lead), ['reason' => $otherReason])->assertSessionHasErrors('reason');

        $reason = $this->in($this->tenant, fn () => LostReason::value('id'));
        $as()->post(route('app.leads.lose', $lead), ['reason' => $reason, 'note' => 'Comprou com outro'])->assertSessionHasNoErrors();

        $row = $this->raw($lead);
        $this->assertSame('lost', $row->status);
        $this->assertSame($this->stage($lead, 'Perdido')->id, $row->stage_id);

        // Encerrado: não muda de etapa até reabrir.
        $as()->post(route('app.leads.stage', $lead), ['stage' => $this->stage($lead, 'Visita')->uuid])->assertSessionHasErrors('lead');
        $as()->post(route('app.leads.reopen', $lead))->assertSessionHasNoErrors();
        // Reaberto sem primeiro contato: volta a aguardar contato.
        $this->assertSame('assigned', $this->raw($lead)->status);
    }

    public function test_first_response_is_only_registered_by_a_contact_from_the_assignee(): void
    {
        $lead = $this->lead($this->agent);

        $this->actingInTenant($this->manager->user, $this->tenant)
            ->post(route('app.leads.interact', $lead), ['type' => 'call', 'body' => 'Gestor ligou']);
        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.leads.interact', $lead), ['type' => 'note', 'body' => 'Só uma anotação']);

        $this->assertNull($this->raw($lead)->first_responded_at);
        $this->assertSame('assigned', $this->raw($lead)->status);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.leads.interact', $lead), ['type' => 'whatsapp', 'body' => 'Mandei mensagem']);

        $this->assertNotNull($this->raw($lead)->first_responded_at);
        $this->assertSame('in_contact', $this->raw($lead)->status);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.leads.interact', $lead), ['type' => 'won', 'body' => 'forjado'])
            ->assertSessionHasErrors('type');
    }

    public function test_timeline_is_immutable(): void
    {
        $lead = $this->lead($this->agent);
        $event = $this->in($this->tenant, fn () => LeadEvent::where('lead_id', $lead->id)->firstOrFail());

        $this->expectException(LogicException::class);
        $this->in($this->tenant, fn () => $event->delete());
    }

    // ------------------------------------------------------------------ visitas

    public function test_visits_reject_overlaps_foreign_urls_and_closed_transitions(): void
    {
        $lead = $this->lead($this->agent);
        $other = $this->lead($this->agent);
        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);
        $at = now()->addDays(2)->setTime(10, 0);

        $as()->post(route('app.leads.visits.store', $lead), ['property' => $this->property->uuid, 'scheduled_at' => $at->toDateTimeString(), 'duration_min' => 60])->assertSessionHasNoErrors();
        $as()->post(route('app.leads.visits.store', $other), ['property' => $this->property->uuid, 'scheduled_at' => $at->copy()->addMinutes(30)->toDateTimeString(), 'duration_min' => 60])->assertSessionHasErrors('scheduled_at');
        $as()->post(route('app.leads.visits.store', $lead), ['property' => $this->property->uuid, 'scheduled_at' => now()->subDay()->toDateTimeString(), 'duration_min' => 60])->assertSessionHasErrors('scheduled_at');

        $visit = $this->in($this->tenant, fn () => Visit::firstOrFail());

        $as()->patch(route('app.leads.visits.update', [$other, $visit]), ['status' => 'done'])->assertNotFound();
        $as()->patch(route('app.leads.visits.update', [$lead, $visit]), ['status' => 'done', 'feedback' => 'Gostou da varanda', 'feedback_rating' => 4])->assertSessionHasNoErrors();
        $as()->patch(route('app.leads.visits.update', [$lead, $visit]), ['status' => 'cancelled'])->assertSessionHasErrors('status');

        $this->assertSame('done', DB::table('visits')->where('id', $visit->id)->value('status'));
    }

    // ------------------------------------------------------------------ propostas

    public function test_accepting_a_proposal_wins_the_lead_and_reserves_the_property(): void
    {
        $lead = $this->lead($this->agent);
        $other = $this->lead($this->agent);
        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);

        $as()->post(route('app.leads.proposals.store', $lead), ['property' => $this->property->uuid, 'kind' => 'sale', 'amount' => '850.000,00'])->assertSessionHasNoErrors();
        $proposal = $this->in($this->tenant, fn () => Proposal::firstOrFail());

        $as()->patch(route('app.leads.proposals.update', [$other, $proposal]), ['action' => 'send'])->assertNotFound();
        $as()->patch(route('app.leads.proposals.update', [$lead, $proposal]), ['action' => 'accept'])->assertSessionHasErrors('action');

        $as()->patch(route('app.leads.proposals.update', [$lead, $proposal]), ['action' => 'send'])->assertSessionHasNoErrors();
        $as()->patch(route('app.leads.proposals.update', [$lead, $proposal]), ['action' => 'accept'])->assertSessionHasNoErrors();

        $this->assertSame(85000000, (int) DB::table('proposals')->value('amount_cents'));
        $this->assertSame('won', $this->raw($lead)->status);
        $this->assertSame('reserved', DB::table('properties')->where('id', $this->property->id)->value('status'));

        $as()->patch(route('app.leads.proposals.update', [$lead, $proposal]), ['action' => 'reject'])->assertSessionHasErrors('action');
    }

    // ------------------------------------------------------------------ tarefas

    public function test_tasks_are_private_to_their_owner_and_management(): void
    {
        $theirLead = $this->lead($this->otherAgent);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.tasks.store'), ['title' => 'Bisbilhotar', 'type' => 'other', 'due_at' => now()->addDay()->toDateTimeString(), 'lead' => $theirLead->uuid])
            ->assertSessionHasErrors('lead');

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.tasks.store'), ['title' => 'Minha tarefa', 'type' => 'call', 'due_at' => now()->addDay()->toDateTimeString(), 'assignee' => $this->otherAgent->uuid])
            ->assertSessionHasNoErrors();

        $task = $this->in($this->tenant, fn () => Task::firstOrFail());
        $this->assertSame($this->agent->user_id, $task->user_id);

        $this->actingInTenant($this->otherAgent->user, $this->tenant)->patch(route('app.tasks.complete', $task))->assertNotFound();
        $this->actingInTenant($this->otherAgent->user, $this->tenant)->delete(route('app.tasks.destroy', $task))->assertNotFound();
        $this->actingInTenant($this->otherAgent->user, $this->tenant)->get(route('app.agenda.index'))->assertDontSee('Minha tarefa');

        $this->actingInTenant($this->manager->user, $this->tenant)->patch(route('app.tasks.complete', $task))->assertRedirect();
        $this->assertNotNull(DB::table('tasks')->where('id', $task->id)->value('done_at'));
    }

    public function test_agent_sees_the_person_of_their_lead_but_not_of_others(): void
    {
        $mine = $this->lead($this->agent, person: ['name' => 'Contato do Meu Lead']);
        $theirs = $this->lead($this->otherAgent, person: ['name' => 'Contato Alheio']);

        [$myPerson, $theirPerson] = $this->in($this->tenant, fn () => [Person::find($mine->person_id), Person::find($theirs->person_id)]);

        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.people.show', $myPerson))->assertOk();
        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.people.show', $theirPerson))->assertNotFound();
        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.dashboard'))->assertOk()->assertSee('Contato do Meu Lead')->assertDontSee('Contato Alheio');
    }
}
