<?php

namespace Tests\Feature\Security;

use App\Actions\LeadWorkflow;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Funis e etapas: só gestão, só na própria imobiliária, e o funil nunca fica quebrado. */
class PipelineSettingsTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private TenantUser $manager;

    private TenantUser $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant();
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->agent = $this->addMember($this->tenant, Role::Agent);
    }

    private function in(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    private function sale(?Tenant $tenant = null): Pipeline
    {
        return $this->in(fn () => Pipeline::with('stages')->where('purpose', 'sale')->firstOrFail(), $tenant);
    }

    private function asManager(): static
    {
        return $this->actingInTenant($this->manager->user, $this->tenant);
    }

    /** @return list<string> */
    private function names(Pipeline $pipeline): array
    {
        return $this->in(fn () => $pipeline->stages()->pluck('name')->all());
    }

    public function test_agents_cannot_see_or_change_pipelines(): void
    {
        $pipeline = $this->sale();
        $stage = $pipeline->stages->first();
        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);

        $as()->get(route('app.pipelines.index'))->assertForbidden();
        $as()->post(route('app.pipelines.store'), ['name' => 'X', 'purpose' => 'sale'])->assertForbidden();
        $as()->patch(route('app.pipelines.stages.update', [$pipeline, $stage]), ['name' => 'Hack', 'probability' => 1])->assertForbidden();
        $as()->delete(route('app.pipelines.stages.destroy', [$pipeline, $stage]))->assertForbidden();
        $this->assertNotSame('Hack', $stage->fresh()->name);
    }

    public function test_other_tenants_pipelines_and_cross_pipeline_stages_are_404(): void
    {
        $other = $this->makeTenant();
        $foreign = $this->sale($other);
        $mine = $this->sale();
        $rent = $this->in(fn () => Pipeline::with('stages')->where('purpose', 'rent')->firstOrFail());

        $this->asManager()->patch(route('app.pipelines.update', $foreign), ['name' => 'Invadido'])->assertNotFound();
        $this->asManager()->post(route('app.pipelines.stages.store', $foreign), ['name' => 'Nova', 'probability' => 10])->assertNotFound();
        $this->asManager()->patch(route('app.pipelines.stages.update', [$mine, $foreign->stages->first()]), ['name' => 'Invadida', 'probability' => 1])->assertNotFound();
        // Etapa do funil de locação pela URL do funil de venda.
        $this->asManager()->delete(route('app.pipelines.stages.destroy', [$mine, $rent->stages->first()]))->assertNotFound();

        $this->assertSame($foreign->name, $this->sale($other)->name);
    }

    public function test_new_pipeline_gets_starter_stages_and_new_stage_goes_before_won_and_lost(): void
    {
        $this->asManager()->post(route('app.pipelines.store'), ['name' => 'Lançamentos', 'purpose' => 'sale', 'is_default' => 1, 'tenant_id' => 999])->assertRedirect();
        $pipeline = $this->in(fn () => Pipeline::where('name', 'Lançamentos')->firstOrFail());

        $this->assertFalse($pipeline->is_default);
        $this->assertSame($this->tenant->id, $pipeline->tenant_id);
        $this->assertSame(['Novo', 'Em atendimento', 'Visita', 'Proposta', 'Ganho', 'Perdido'], $this->names($pipeline));

        $this->asManager()->post(route('app.pipelines.stages.store', $pipeline), ['name' => 'Documentação', 'probability' => 90, 'sla_hours' => 48, 'is_won' => 1])->assertRedirect();
        $this->assertSame(['Novo', 'Em atendimento', 'Visita', 'Proposta', 'Documentação', 'Ganho', 'Perdido'], $this->names($pipeline));
        $this->assertSame(1, $this->in(fn () => $pipeline->stages()->where('is_won', true)->count()));
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $this->in(fn () => $pipeline->stages()->pluck('position')->all()));
    }

    public function test_moving_keeps_closing_stages_last_and_closing_stages_are_protected(): void
    {
        $pipeline = $this->sale();
        $before = $this->names($pipeline);
        $first = $pipeline->stages[0];
        $won = $pipeline->stages->firstWhere('is_won', true);

        $this->asManager()->patch(route('app.pipelines.stages.move', [$pipeline, $first]), ['direction' => 'down'])->assertRedirect();
        $after = $this->names($pipeline);
        $this->assertSame([$before[1], $before[0]], array_slice($after, 0, 2));
        $this->assertSame(array_slice($before, -2), array_slice($after, -2));

        $this->asManager()->patch(route('app.pipelines.stages.move', [$pipeline, $won]), ['direction' => 'up'])->assertStatus(422);
        $this->asManager()->delete(route('app.pipelines.stages.destroy', [$pipeline, $won]))->assertStatus(422);

        // Ganho continua 100% mesmo que tentem mudar.
        $this->asManager()->patch(route('app.pipelines.stages.update', [$pipeline, $won]), ['name' => 'Fechado', 'probability' => 5, 'is_won' => 0])->assertRedirect();
        $this->assertSame(['Fechado', 100, true], [$won->fresh()->name, $won->fresh()->probability, $won->fresh()->is_won]);
    }

    public function test_stage_with_leads_needs_a_valid_destination_in_the_same_pipeline(): void
    {
        $pipeline = $this->sale();
        $rent = $this->in(fn () => Pipeline::with('stages')->where('purpose', 'rent')->firstOrFail());
        $lead = $this->in(fn () => app(LeadWorkflow::class)->create(
            $this->manager, null, ['name' => 'Cliente', 'phone' => '+5511977776666'], $pipeline, null, null, 'warm', $this->agent, null, distribute: false,
        ));
        $stage = $this->in(fn () => PipelineStage::findOrFail($lead->stage_id));
        $won = $pipeline->stages->firstWhere('is_won', true);
        $target = $pipeline->stages->reject->isClosing()->firstWhere('id', '!=', $stage->id);
        $delete = fn (array $data) => $this->asManager()->delete(route('app.pipelines.stages.destroy', [$pipeline, $stage]), $data);

        $delete([])->assertSessionHasErrors('move_to');
        $delete(['move_to' => $rent->stages->first()->uuid])->assertSessionHasErrors('move_to'); // outro funil
        $delete(['move_to' => $won->uuid])->assertSessionHasErrors('move_to');                    // etapa de fechamento
        $delete(['move_to' => $stage->uuid])->assertSessionHasErrors('move_to');                  // ela mesma
        $this->assertNotNull($stage->fresh());

        $delete(['move_to' => $target->uuid])->assertRedirect();
        $this->assertNull($this->in(fn () => PipelineStage::find($stage->id)));
        $this->assertSame($target->id, $this->in(fn () => Lead::findOrFail($lead->id)->stage_id));
    }

    public function test_last_open_stage_default_pipeline_and_pipeline_with_leads_cannot_be_deleted(): void
    {
        $pipeline = $this->sale();
        $open = $pipeline->stages->reject->isClosing()->values();

        foreach ($open->slice(1) as $stage) {
            $this->asManager()->delete(route('app.pipelines.stages.destroy', [$pipeline, $stage]))->assertRedirect();
        }
        $this->asManager()->delete(route('app.pipelines.stages.destroy', [$pipeline, $open[0]]))->assertSessionHasErrors('stage');
        $this->assertSame(3, $this->in(fn () => $pipeline->stages()->count()));

        $this->asManager()->delete(route('app.pipelines.destroy', $pipeline))->assertSessionHasErrors('pipeline'); // padrão

        $rent = $this->in(fn () => Pipeline::where('purpose', 'rent')->firstOrFail());
        $this->in(fn () => app(LeadWorkflow::class)->create(
            $this->manager, null, ['name' => 'Inquilino', 'phone' => '+5511966665555'], $rent, null, null, 'warm', $this->agent, null, distribute: false,
        ));
        $this->asManager()->delete(route('app.pipelines.destroy', $rent))->assertSessionHasErrors('pipeline');
        $this->assertNotNull($this->in(fn () => Pipeline::find($rent->id)));
    }

    public function test_only_one_default_pipeline_and_page_renders(): void
    {
        $rent = $this->in(fn () => Pipeline::where('purpose', 'rent')->firstOrFail());

        $this->asManager()->patch(route('app.pipelines.update', $rent), ['name' => 'Aluguel', 'is_default' => 1])->assertRedirect();

        $this->assertSame(['Aluguel'], $this->in(fn () => Pipeline::where('is_default', true)->pluck('name')->all()));
        $this->asManager()->get(route('app.pipelines.index'))->assertOk()->assertSee('Aluguel')->assertSee('Adicionar etapa');
    }
}
