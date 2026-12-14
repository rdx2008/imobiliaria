<?php

namespace Tests\Feature\Security;

use App\Actions\LeadWorkflow;
use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Models\CommissionSplit;
use App\Models\Deal;
use App\Models\Lead;
use App\Models\Pipeline;
use App\Models\Property;
use App\Models\SecurityEvent;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Negócios e comissões: dinheiro calculado no servidor, cada um vê só a sua parte, nada cruza imobiliárias. */
class DealTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private TenantUser $manager;

    private TenantUser $ana;

    private TenantUser $bruno;

    private TenantUser $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant();
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->ana = $this->addMember($this->tenant, Role::Agent);
        $this->bruno = $this->addMember($this->tenant, Role::Agent);
        $this->finance = $this->addMember($this->tenant, Role::Finance);
    }

    private function in(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    /** Lead da Ana com proposta aceita: R$ 500.000,00 com 6% de comissão. */
    private function deal(?Tenant $tenant = null, ?TenantUser $manager = null, ?TenantUser $agent = null): Deal
    {
        $manager ??= $this->manager;
        $agent ??= $this->ana;

        return $this->in(function () use ($manager, $agent) {
            $property = Property::factory()->create(['status' => PropertyStatus::Available]);
            $property->forceFill(['commission_percent' => 6])->save();
            $workflow = app(LeadWorkflow::class);

            $lead = $workflow->create($manager, null, ['name' => 'Cliente Final', 'phone' => '+5511'.fake()->unique()->numerify('9########')],
                Pipeline::where('purpose', 'sale')->firstOrFail(), null, $property, 'hot', $agent, null, distribute: false);
            $proposal = $workflow->createProposal($lead, $property, 'sale', 50_000_000, null, null, null, $agent);
            $workflow->decideProposal($lead, $proposal, 'send', $agent);
            $workflow->decideProposal($lead, $proposal, 'accept', $agent);

            return Deal::with('splits')->where('lead_id', $lead->id)->sole();
        }, $tenant);
    }

    private function as(TenantUser $member): static
    {
        return $this->actingInTenant($member->user, $this->tenant);
    }

    /** @param  list<array<string, mixed>>  $splits */
    private function save(Deal $deal, array $splits, array $extra = [], ?TenantUser $as = null)
    {
        return $this->as($as ?? $this->manager)->put(route('app.deals.update', $deal), $extra + ['amount' => '500.000,00', 'commission_percent' => '6', 'splits' => $splits]);
    }

    public function test_accepting_a_proposal_opens_a_deal_with_everything_for_the_agency(): void
    {
        $deal = $this->deal();

        $this->assertSame(['open', 50_000_000, 3_000_000], [$deal->status, $deal->amount_cents, $deal->commission_total_cents]);
        $this->assertSame([['imobiliaria', null, 3_000_000]], $deal->splits->map(fn ($s) => [$s->role, $s->user_id, $s->amount_cents])->all());
        $this->assertSame(PropertyStatus::Reserved, $this->in(fn () => Property::findOrFail($deal->property_id)->status));
    }

    public function test_amounts_come_from_percentages_and_always_add_up(): void
    {
        $deal = $this->deal();

        $this->save($deal, [
            ['role' => 'vendedor', 'member' => $this->ana->uuid, 'percent' => '33,33', 'amount_cents' => 99_999_999],
            ['role' => 'captador', 'member' => $this->bruno->uuid, 'percent' => '33,33'],
            ['role' => '', 'percent' => ''],
            ['role' => 'imobiliaria', 'percent' => '33,34'],
        ], ['amount' => '333.333,33', 'commission_percent' => '5.55', 'commission_total_cents' => 1, 'status' => 'paid', 'tenant_id' => 999])->assertRedirect(route('app.deals.show', $deal));

        $deal = $this->in(fn () => Deal::with('splits')->findOrFail($deal->id));

        $this->assertSame(['open', 33_333_333, 1_850_000, $this->tenant->id], [$deal->status, $deal->amount_cents, $deal->commission_total_cents, $deal->tenant_id]);
        $this->assertSame(1_850_000, $deal->splits->sum('amount_cents'));
        $this->assertSame([616_605, 616_605, 616_790], $deal->splits->pluck('amount_cents')->all());
        $this->assertSame(1, SecurityEvent::where('event', 'deal.updated')->count());
    }

    public function test_splits_must_total_100_and_point_to_team_members_of_this_tenant(): void
    {
        $deal = $this->deal();
        $other = $this->makeTenant();
        $foreign = $this->addMember($other, Role::Agent);

        $this->save($deal, [['role' => 'vendedor', 'member' => $this->ana->uuid, 'percent' => '60'], ['role' => 'imobiliaria', 'percent' => '50']])->assertSessionHasErrors('splits');
        $this->save($deal, [['role' => 'vendedor', 'member' => $this->ana->uuid, 'percent' => '40']])->assertSessionHasErrors('splits');
        $this->save($deal, [['role' => 'vendedor', 'member' => '', 'percent' => '100']])->assertSessionHasErrors('splits.0.member');
        $this->save($deal, [['role' => 'vendedor', 'member' => $foreign->uuid, 'percent' => '100']])->assertSessionHasErrors('splits.0.member');
        $this->save($deal, [['role' => 'dono', 'percent' => '100']])->assertSessionHasErrors('splits.0.role');
        $this->save($deal, [['role' => 'imobiliaria', 'percent' => '-5'], ['role' => 'imobiliaria', 'percent' => '105']])->assertSessionHasErrors();

        $this->assertSame(0, $this->in(fn () => CommissionSplit::where('user_id', $foreign->user_id)->count(), $other));
        $this->assertSame(1, $this->in(fn () => CommissionSplit::where('deal_id', $deal->id)->count()));
    }

    public function test_agents_cannot_open_deals_and_see_only_their_own_commission(): void
    {
        $deal = $this->deal();
        $this->save($deal, [
            ['role' => 'vendedor', 'member' => $this->ana->uuid, 'percent' => '40'],
            ['role' => 'imobiliaria', 'percent' => '60'],
        ])->assertRedirect();

        foreach ([$this->ana, $this->bruno] as $agent) {
            $this->as($agent)->get(route('app.deals.index'))->assertForbidden();
            $this->as($agent)->get(route('app.deals.show', $deal))->assertForbidden();
            $this->save($deal, [['role' => 'vendedor', 'member' => $agent->uuid, 'percent' => '100']], as: $agent)->assertForbidden();
            $this->as($agent)->patch(route('app.deals.transition', $deal), ['action' => 'pay'])->assertForbidden();
        }

        $this->as($this->ana)->get(route('app.commissions.mine'))->assertOk()->assertSee('12.000,00');
        $this->as($this->bruno)->get(route('app.commissions.mine'))->assertOk()->assertDontSee('12.000,00');

        // No lead, a Ana vê a própria parte e não a divisão completa nem o link da gestão.
        $lead = $this->in(fn () => Lead::findOrFail($deal->lead_id));
        $this->as($this->ana)->get(route('app.leads.show', $lead))->assertOk()->assertSee('12.000,00')->assertDontSee('18.000,00')->assertDontSee(route('app.deals.show', $deal));
    }

    public function test_finance_follows_the_money_but_cannot_change_values_or_cancel(): void
    {
        $deal = $this->deal();

        $this->as($this->finance)->get(route('app.deals.index'))->assertOk();
        $this->as($this->finance)->get(route('app.deals.show', $deal))->assertOk()->assertDontSee('name="amount"', false);
        $this->save($deal, [['role' => 'imobiliaria', 'percent' => '100']], as: $this->finance)->assertForbidden();
        $this->as($this->finance)->patch(route('app.deals.transition', $deal), ['action' => 'cancel', 'reason' => 'x'])->assertForbidden();

        $this->as($this->finance)->patch(route('app.deals.transition', $deal), ['action' => 'pay'])->assertSessionHasErrors('action'); // ainda não assinado
        $this->as($this->finance)->patch(route('app.deals.transition', $deal), ['action' => 'sign'])->assertRedirect();
        $this->assertSame(PropertyStatus::Sold, $this->in(fn () => Property::findOrFail($deal->property_id)->status));
        $this->as($this->finance)->patch(route('app.deals.transition', $deal), ['action' => 'pay'])->assertRedirect();
        $this->assertSame('paid', $this->in(fn () => Deal::findOrFail($deal->id)->status));
    }

    public function test_paid_and_cancelled_deals_are_frozen_and_cancel_frees_the_property(): void
    {
        $paid = $this->deal();
        $this->as($this->manager)->patch(route('app.deals.transition', $paid), ['action' => 'sign']);
        $this->as($this->manager)->patch(route('app.deals.transition', $paid), ['action' => 'pay']);

        $this->save($paid, [['role' => 'vendedor', 'member' => $this->ana->uuid, 'percent' => '100']])->assertSessionHasErrors('deal');
        $this->as($this->manager)->patch(route('app.deals.transition', $paid), ['action' => 'cancel', 'reason' => 'desistiu'])->assertSessionHasErrors('action');
        $this->assertSame(['imobiliaria'], $this->in(fn () => CommissionSplit::where('deal_id', $paid->id)->pluck('role')->all()));

        $cancelled = $this->deal();
        $this->as($this->manager)->patch(route('app.deals.transition', $cancelled), ['action' => 'cancel'])->assertSessionHasErrors('reason');
        $this->as($this->manager)->patch(route('app.deals.transition', $cancelled), ['action' => 'cancel', 'reason' => 'Financiamento negado'])->assertRedirect();

        $this->assertSame(PropertyStatus::Available, $this->in(fn () => Property::findOrFail($cancelled->property_id)->status));
        $this->save($cancelled, [['role' => 'imobiliaria', 'percent' => '100']])->assertSessionHasErrors('deal');
        $this->assertSame(3, SecurityEvent::where('event', 'deal.status_changed')->count());
    }

    public function test_deals_of_another_tenant_are_404_and_never_listed(): void
    {
        $other = $this->makeTenant();
        $otherManager = $this->addMember($other, Role::Manager);
        $otherAgent = $this->addMember($other, Role::Agent);
        $foreign = $this->deal($other, $otherManager, $otherAgent);
        $mine = $this->deal();

        $this->as($this->manager)->get(route('app.deals.show', $foreign))->assertNotFound();
        $this->save($foreign, [['role' => 'vendedor', 'member' => $this->ana->uuid, 'percent' => '100']])->assertNotFound();
        $this->as($this->manager)->patch(route('app.deals.transition', $foreign), ['action' => 'cancel', 'reason' => 'x'])->assertNotFound();

        $this->as($this->manager)->get(route('app.deals.index'))->assertOk()
            ->assertSee(route('app.deals.show', $mine))->assertDontSee(route('app.deals.show', $foreign));
        $this->assertSame('open', $this->in(fn () => Deal::findOrFail($foreign->id)->status, $other));
    }
}
