<?php

namespace Tests\Feature\Security;

use App\Actions\LeadWorkflow;
use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Models\CommissionRule;
use App\Models\Deal;
use App\Models\Pipeline;
use App\Models\Property;
use App\Models\SecurityEvent;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Regra padrão de comissão: só a gestão altera, cada imobiliária tem a sua, aplicada a negócios novos. */
class CommissionRuleTest extends TestCase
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
    }

    private function in(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    private function as(TenantUser $member, ?Tenant $tenant = null): static
    {
        return $this->actingInTenant($member->user, $tenant ?? $this->tenant);
    }

    private function setRule(string $seller, string $captor, ?TenantUser $as = null, ?Tenant $tenant = null)
    {
        return $this->as($as ?? $this->manager, $tenant)->patch(route('app.commission.update'), ['seller_percent' => $seller, 'captor_percent' => $captor]);
    }

    /** Proposta aceita de R$ 500.000,00 com 6% (R$ 30.000,00 de comissão); lead da Ana, imóvel captado por $captor. */
    private function deal(?TenantUser $captor, ?TenantUser $agent = null): Deal
    {
        $agent ??= $this->ana;

        return $this->in(function () use ($captor, $agent) {
            $property = Property::factory()->create(['status' => PropertyStatus::Available]);
            $property->forceFill(['commission_percent' => 6, 'captured_by_user_id' => $captor?->user_id])->save();
            $workflow = app(LeadWorkflow::class);

            $lead = $workflow->create($this->manager, null, ['name' => 'Cliente', 'phone' => '+5511'.fake()->unique()->numerify('9########')],
                Pipeline::where('purpose', 'sale')->firstOrFail(), null, $property, 'hot', $agent, null, distribute: false);
            $proposal = $workflow->createProposal($lead, $property, 'sale', 50_000_000, null, null, null, $agent);
            $workflow->decideProposal($lead, $proposal, 'send', $agent);
            $workflow->decideProposal($lead, $proposal, 'accept', $agent);

            return Deal::with('splits')->where('lead_id', $lead->id)->sole();
        });
    }

    private function splits(Deal $deal): array
    {
        return $deal->splits->map(fn ($s) => [$s->role, $s->user_id, (string) $s->percent, $s->amount_cents])->all();
    }

    public function test_new_deals_follow_the_rule_and_add_up(): void
    {
        $this->setRule('30', '12,5')->assertSessionHasNoErrors()->assertRedirect();

        $deal = $this->deal($this->bruno);

        $this->assertSame([
            ['vendedor', $this->ana->user_id, '30.00', 900_000],
            ['captador', $this->bruno->user_id, '12.50', 375_000],
            ['imobiliaria', null, '57.50', 1_725_000],
        ], $this->splits($deal));
        $this->assertSame($deal->commission_total_cents, $deal->splits->sum('amount_cents'));
    }

    public function test_missing_or_inactive_people_give_their_share_to_the_agency(): void
    {
        $this->setRule('30', '20');

        $this->assertSame([['vendedor', $this->ana->user_id, '30.00', 900_000], ['imobiliaria', null, '70.00', 2_100_000]], $this->splits($this->deal(null)));

        $this->in(fn () => $this->bruno->forceFill(['is_active' => false])->save());
        $this->assertSame([['vendedor', $this->ana->user_id, '30.00', 900_000], ['imobiliaria', null, '70.00', 2_100_000]], $this->splits($this->deal($this->bruno)));

        // Vendedor que também captou recebe as duas partes.
        $this->assertSame([
            ['vendedor', $this->ana->user_id, '30.00', 900_000],
            ['captador', $this->ana->user_id, '20.00', 600_000],
            ['imobiliaria', null, '50.00', 1_500_000],
        ], $this->splits($this->deal($this->ana)));
    }

    public function test_without_a_rule_everything_stays_with_the_agency_and_old_deals_do_not_change(): void
    {
        $before = $this->deal($this->bruno);
        $this->assertSame([['imobiliaria', null, '100.00', 3_000_000]], $this->splits($before));

        $this->setRule('50', '50');
        $this->assertSame([['imobiliaria', null, '100.00', 3_000_000]], $this->splits($this->in(fn () => Deal::with('splits')->findOrFail($before->id))));
        // 100% distribuído: sem linha zerada da imobiliária.
        $this->assertSame([['vendedor', $this->ana->user_id, '50.00', 1_500_000], ['captador', $this->bruno->user_id, '50.00', 1_500_000]], $this->splits($this->deal($this->bruno)));
    }

    public function test_invalid_values_are_rejected(): void
    {
        foreach ([['80', '30'], ['101', '0'], ['-5', '10'], ['abc', '10'], ['10.555', '0'], ['', '10'], ['1e2', '0']] as [$seller, $captor]) {
            $this->setRule($seller, $captor)->assertSessionHasErrors();
        }

        $this->assertSame(0, $this->in(fn () => CommissionRule::count()));
    }

    public function test_only_owner_and_manager_and_each_tenant_has_its_own_rule(): void
    {
        $finance = $this->addMember($this->tenant, Role::Finance);

        foreach ([$this->ana, $finance] as $member) {
            $this->as($member)->get(route('app.commission.edit'))->assertForbidden();
            $this->setRule('90', '10', $member)->assertForbidden();
        }

        $this->as($this->manager)->get(route('app.commission.edit'))->assertOk()->assertSee('Divisão de comissão');
        $this->setRule('25', '10')->assertRedirect();

        $other = $this->makeTenant();
        $foreignOwner = $this->addMember($other, Role::Owner);
        $this->as($foreignOwner, $other)->get(route('app.commission.edit'))->assertOk()->assertSee('value="0"', false);
        $this->setRule('5', '5', $foreignOwner, $other)->assertRedirect();

        $this->assertSame(['25.00', '10.00'], $this->in(fn () => [(string) CommissionRule::sole()->seller_percent, (string) CommissionRule::sole()->captor_percent]));
        $this->assertSame(['5.00', '5.00'], $this->in(fn () => [(string) CommissionRule::sole()->seller_percent, (string) CommissionRule::sole()->captor_percent], $other));
        $this->assertSame(2, SecurityEvent::where('event', 'commission.rule_updated')->count());
    }
}
