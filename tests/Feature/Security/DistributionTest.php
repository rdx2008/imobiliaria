<?php

namespace Tests\Feature\Security;

use App\Actions\LeadWorkflow;
use App\Enums\Role;
use App\Jobs\CheckLeadSla;
use App\Models\Lead;
use App\Models\LeadDistributionRule;
use App\Models\Pipeline;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class DistributionTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private TenantUser $manager;

    private TenantUser $ana;

    private TenantUser $bruno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->makeTenant();
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->ana = $this->addMember($this->tenant, Role::Agent);
        $this->bruno = $this->addMember($this->tenant, Role::Agent);
        $this->addMember($this->tenant, Role::Finance);
        $this->manager->forceFill(['receives_leads' => false])->save();
    }

    private function in(Tenant $tenant, callable $callback): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant, $callback);
    }

    /** Lead criado pela gestão passando pela roleta. */
    private function viaRoulette(string $purpose = 'sale', ?Tenant $tenant = null, ?TenantUser $creator = null): Lead
    {
        $tenant ??= $this->tenant;
        $creator ??= $this->manager;

        return $this->in($tenant, fn () => app(LeadWorkflow::class)->create(
            $creator, null, ['name' => 'Cliente', 'phone' => '+5511'.fake()->unique()->numerify('9########')],
            Pipeline::where('purpose', $purpose)->firstOrFail(), null, null, 'warm', null, null, distribute: true,
        ));
    }

    private function rule(array $attributes): LeadDistributionRule
    {
        return $this->in($this->tenant, function () use ($attributes) {
            $rule = new LeadDistributionRule;
            $rule->name = $attributes['name'] ?? 'Regra';
            $rule->priority = $attributes['priority'] ?? 10;
            $rule->strategy = $attributes['strategy'] ?? 'round_robin';
            $rule->sla_minutes = $attributes['sla_minutes'] ?? 10;
            $rule->conditions = $attributes['conditions'] ?? null;
            $rule->target_user_ids = $attributes['target_user_ids'] ?? null;
            $rule->schedule = $attributes['schedule'] ?? null;
            $rule->save();

            return $rule;
        });
    }

    // ------------------------------------------------------------------ roleta

    public function test_default_round_robin_alternates_between_eligible_agents_only(): void
    {
        $owners = collect(range(1, 4))->map(fn () => $this->viaRoulette()->assigned_user_id)->all();

        $this->assertSame([$this->ana->user_id, $this->bruno->user_id, $this->ana->user_id, $this->bruno->user_id], $owners);
        $this->assertSame(4, DB::table('lead_assignments')->count());
    }

    public function test_paused_inactive_and_deactivated_users_never_receive(): void
    {
        $this->ana->forceFill(['receives_leads' => false])->save();
        $carla = $this->addMember($this->tenant, Role::Agent, active: false);
        $dani = $this->addMember($this->tenant, Role::Agent);
        User::whereKey($dani->user_id)->update(['is_active' => false]);

        $owners = collect(range(1, 3))->map(fn () => $this->viaRoulette()->assigned_user_id)->unique()->values()->all();

        $this->assertSame([$this->bruno->user_id], $owners);
        $this->assertNotContains($carla->user_id, $owners);
    }

    public function test_rule_conditions_targets_and_schedule_are_respected(): void
    {
        $this->rule(['name' => 'Locação com Bruno', 'conditions' => ['purposes' => ['rent']], 'target_user_ids' => [$this->bruno->user_id], 'sla_minutes' => 5]);
        $this->rule(['name' => 'Madrugada', 'priority' => 1, 'schedule' => ['days' => [1, 2, 3, 4, 5, 6, 7], 'start' => '02:00', 'end' => '02:01'], 'target_user_ids' => [$this->ana->user_id]]);

        $rent = $this->viaRoulette('rent');
        $this->assertSame($this->bruno->user_id, $rent->assigned_user_id);
        $this->assertEqualsWithDelta(now()->addMinutes(5)->timestamp, $rent->first_response_due_at->timestamp, 5);
        $this->assertNotNull($rent->rule_id);

        // Venda não bate a regra de locação: rodízio padrão entre corretores.
        $sale = $this->viaRoulette('sale');
        $this->assertNull($sale->rule_id);
        $this->assertContains($sale->assigned_user_id, [$this->ana->user_id, $this->bruno->user_id]);
    }

    public function test_rule_without_targets_never_sends_to_owner_or_manager(): void
    {
        $this->manager->forceFill(['receives_leads' => true])->save();
        $this->rule(['name' => 'Geral']);

        $owners = collect(range(1, 4))->map(fn () => $this->viaRoulette()->assigned_user_id)->unique()->sort()->values()->all();

        $this->assertSame(collect([$this->ana->user_id, $this->bruno->user_id])->sort()->values()->all(), $owners);
    }

    public function test_least_open_strategy_picks_who_has_fewer_open_leads(): void
    {
        $this->rule(['strategy' => 'least_open']);

        $this->in($this->tenant, fn () => app(LeadWorkflow::class)->create(
            $this->ana, null, ['name' => 'Já da Ana', 'phone' => '+5511900000001'], Pipeline::firstOrFail(), null, null, 'warm', $this->ana, null,
        ));

        $this->assertSame($this->bruno->user_id, $this->viaRoulette()->assigned_user_id);
    }

    public function test_agent_creating_a_lead_keeps_it_even_asking_for_roulette(): void
    {
        $pipeline = $this->in($this->tenant, fn () => Pipeline::where('purpose', 'sale')->value('uuid'));

        $this->actingInTenant($this->ana->user, $this->tenant)
            ->post(route('app.leads.store'), ['name' => 'Meu', 'phone' => '11 98888-0000', 'pipeline' => $pipeline, 'temperature' => 'warm', 'assignee' => 'roleta'])
            ->assertRedirect();

        $this->assertSame($this->ana->user_id, DB::table('leads')->value('assigned_user_id'));
    }

    // ------------------------------------------------------------------ SLA

    public function test_sla_breach_reassigns_to_someone_else_and_keeps_history(): void
    {
        $lead = $this->viaRoulette();
        $first = $lead->assigned_user_id;

        $this->travel(20)->minutes();
        CheckLeadSla::dispatchSync();

        $row = DB::table('leads')->where('id', $lead->id)->first();

        $this->assertNotSame($first, $row->assigned_user_id);
        $this->assertSame(1, $row->sla_breaches);
        $this->assertSame('assigned', $row->status);
        $this->assertSame('sla_breach', DB::table('lead_assignments')->where('lead_id', $lead->id)->where('user_id', $first)->value('release_reason'));
        $this->assertSame(1, DB::table('lead_events')->where('lead_id', $lead->id)->where('type', 'sla_breached')->count());

        // O segundo também estoura: sem mais ninguém, o lead fica sem responsável.
        $this->travel(20)->minutes();
        CheckLeadSla::dispatchSync();

        $row = DB::table('leads')->where('id', $lead->id)->first();
        $this->assertNull($row->assigned_user_id);
        $this->assertSame('new', $row->status);
    }

    public function test_contact_before_the_deadline_stops_the_redistribution(): void
    {
        $lead = $this->viaRoulette();
        $owner = $lead->assigned_user_id === $this->ana->user_id ? $this->ana : $this->bruno;

        $this->actingInTenant($owner->user, $this->tenant)
            ->post(route('app.leads.interact', $lead), ['type' => 'call', 'body' => 'Liguei']);

        $this->travel(30)->minutes();
        CheckLeadSla::dispatchSync();

        $this->assertSame($owner->user_id, DB::table('leads')->where('id', $lead->id)->value('assigned_user_id'));
        $this->assertNotNull(DB::table('lead_assignments')->where('lead_id', $lead->id)->value('responded_at'));
    }

    public function test_sla_redistribution_never_crosses_tenants(): void
    {
        $other = $this->makeTenant();
        $otherManager = $this->addMember($other, Role::Manager);
        $otherAgent = $this->addMember($other, Role::Agent);
        $otherManager->forceFill(['receives_leads' => false])->save();

        $lead = $this->viaRoulette('sale', $other, $otherManager);
        $this->assertSame($otherAgent->user_id, $lead->assigned_user_id);

        $this->travel(20)->minutes();
        CheckLeadSla::dispatchSync();

        $row = DB::table('leads')->where('id', $lead->id)->first();
        $this->assertNull($row->assigned_user_id, 'Só havia um corretor na outra imobiliária: ninguém de fora pode receber.');
        $this->assertSame(0, DB::table('lead_assignments')->where('lead_id', $lead->id)->whereIn('user_id', [$this->ana->user_id, $this->bruno->user_id])->count());
    }

    // ------------------------------------------------------------------ telas de gestão

    public function test_agents_cannot_reach_management_screens(): void
    {
        $rule = $this->rule([]);
        $as = fn () => $this->actingInTenant($this->ana->user, $this->tenant);

        $as()->get(route('app.distribution.index'))->assertForbidden();
        $as()->post(route('app.distribution.store'), ['name' => 'x', 'priority' => 1, 'strategy' => 'round_robin', 'sla_minutes' => 5])->assertForbidden();
        $as()->delete(route('app.distribution.destroy', $rule))->assertForbidden();
        $as()->get(route('app.management.dashboard'))->assertForbidden();
        $as()->get(route('app.reports.index'))->assertForbidden();
        $as()->get(route('app.reports.export', ['tipo' => 'corretores']))->assertForbidden();
        $as()->patch(route('app.team.distribution', $this->bruno), ['receives_leads' => 0, 'lead_weight' => 1])->assertForbidden();

        $this->assertSame(1, DB::table('lead_distribution_rules')->count());
        $this->assertSame(1, (int) DB::table('tenant_users')->where('id', $this->bruno->id)->value('receives_leads'));
    }

    public function test_rules_and_members_of_another_tenant_are_out_of_reach(): void
    {
        $other = $this->makeTenant();
        $stranger = $this->addMember($other, Role::Agent);
        $foreignRule = $this->in($other, function () {
            $rule = new LeadDistributionRule;
            $rule->name = 'Alheia';
            $rule->strategy = 'round_robin';
            $rule->save();

            return $rule;
        });

        $as = fn () => $this->actingInTenant($this->manager->user, $this->tenant);

        $as()->patch(route('app.distribution.update', $foreignRule), ['name' => 'Invadida', 'priority' => 1, 'strategy' => 'round_robin', 'sla_minutes' => 5])->assertNotFound();
        $as()->delete(route('app.distribution.destroy', $foreignRule))->assertNotFound();
        $as()->patch(route('app.team.distribution', $stranger), ['receives_leads' => 0, 'lead_weight' => 1])->assertNotFound();

        $as()->post(route('app.distribution.store'), [
            'name' => 'Com estranho', 'priority' => 1, 'strategy' => 'fixed_user', 'sla_minutes' => 5, 'targets' => [$stranger->uuid],
        ])->assertSessionHasErrors('targets');

        $this->assertSame('Alheia', DB::table('lead_distribution_rules')->where('id', $foreignRule->id)->value('name'));
        $this->assertSame(1, DB::table('lead_distribution_rules')->count());
    }

    public function test_manager_creates_rule_and_simulator_writes_nothing(): void
    {
        $this->actingInTenant($this->manager->user, $this->tenant)
            ->post(route('app.distribution.store'), [
                'name' => 'Portais', 'priority' => 5, 'strategy' => 'fixed_user', 'sla_minutes' => 7,
                'source_kinds' => ['portal'], 'targets' => [$this->bruno->uuid, $this->ana->uuid],
                'days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '18:00', 'price_min' => '100.000,00',
            ])->assertSessionHasNoErrors();

        $rule = DB::table('lead_distribution_rules')->first();
        $this->assertSame([$this->bruno->user_id, $this->ana->user_id], json_decode($rule->target_user_ids, true));
        $this->assertSame(10000000, json_decode($rule->conditions, true)['price_min_cents']);

        $before = [DB::table('leads')->count(), DB::table('lead_assignments')->count()];
        $pipeline = $this->in($this->tenant, fn () => Pipeline::value('uuid'));

        $this->actingInTenant($this->manager->user, $this->tenant)
            ->get(route('app.distribution.index', ['simular' => 1, 'sim_pipeline' => $pipeline]))
            ->assertOk()->assertSee('Iria para');

        $this->assertSame($before, [DB::table('leads')->count(), DB::table('lead_assignments')->count()]);
    }

    public function test_csv_export_neutralizes_spreadsheet_formulas(): void
    {
        User::whereKey($this->ana->user_id)->update(['name' => '=HYPERLINK("http://mal.example","x")']);

        $response = $this->actingInTenant($this->manager->user, $this->tenant)
            ->get(route('app.reports.export', ['tipo' => 'corretores']));

        $response->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString("\n=HYPERLINK", $csv);
        $this->assertStringNotContainsString(';=HYPERLINK', $csv);
    }

    public function test_dashboard_partial_refresh_has_no_layout(): void
    {
        $this->actingInTenant($this->manager->user, $this->tenant)
            ->get(route('app.management.dashboard', ['parcial' => 1]))
            ->assertOk()
            ->assertSee('Atualizado às')
            ->assertDontSee('<html', false);
    }
}
