<?php

namespace Tests\Feature\Security;

use App\Actions\DescribeProperty;
use App\Enums\Role;
use App\Models\Person;
use App\Models\Property;
use App\Models\SecurityEvent;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Ai\AiClient;
use App\Support\Ai\AiUnavailableException;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\Support\ScriptedAiClient;
use Tests\TestCase;

/** Descrição sugerida pela IA: só dados permitidos saem, nada é salvo sozinho, acesso de quem edita. */
class PropertyDescriptionTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const SUGGESTION = "Apartamento de 3 quartos na Vila Mariana, com varanda gourmet e área útil de 92 m².\n\nCondomínio com piscina e academia.";

    private Tenant $tenant;

    private TenantUser $manager;

    private Property $property;

    private ScriptedAiClient $ai;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key' => 'sk-test']);

        $this->ai = new ScriptedAiClient;
        $this->app->instance(AiClient::class, $this->ai);

        $this->tenant = $this->makeTenant();
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->property = $this->in(function () {
            $owner = Person::factory()->create(['name' => 'Proprietário Sigiloso']);
            $property = Property::factory()->create(['description' => 'Texto original.', 'keys_location' => 'Chave no cofre 77']);
            $property->forceFill(['owner_person_id' => $owner->id])->save();

            return $property;
        });
    }

    private function in(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    /** O que o formulário de edição envia (com mudanças ainda não salvas). */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Apartamento com varanda gourmet',
            'purpose' => 'sale',
            'type_id' => $this->property->type_id,
            'sale_price' => '950.000,00',
            'bedrooms' => 3,
            'suites' => 1,
            'parking' => 2,
            'area_useful' => '92',
            'features' => ['varanda_gourmet', 'piscina', 'academia', 'inventada'],
            'description' => 'Rascunho que a pessoa estava escrevendo',
            'address' => ['street' => 'Rua Secreta', 'number' => '1234', 'complement' => 'ap 81', 'neighborhood' => 'Vila Mariana', 'city' => 'São Paulo', 'state' => 'SP', 'zip' => '04101-000'],
            'latitude' => '-23.5870000',
            'longitude' => '-46.6390000',
            'show_address_level' => 'neighborhood',
            'keys_location' => 'Chave no cofre 77',
            'owner_person' => null,
        ];
    }

    private function describe(TenantUser $as, array $form = [], ?Tenant $tenant = null, ?Property $property = null)
    {
        return $this->actingInTenant($as->user, $tenant ?? $this->tenant)
            ->patch(route('app.properties.describe', $property ?? $this->property), $form ?: $this->form());
    }

    public function test_suggestion_returns_to_the_form_without_saving_and_keeps_unsaved_edits(): void
    {
        $this->ai->push(ScriptedAiClient::text(self::SUGGESTION));

        $this->describe($this->manager)
            ->assertRedirect(route('app.properties.edit', $this->property))
            ->assertSessionHas('status')
            ->assertSessionHasInput('description', self::SUGGESTION)
            ->assertSessionHasInput('title', 'Apartamento com varanda gourmet')
            ->assertSessionHasInput('sale_price', '950.000,00');

        $this->assertSame('Texto original.', $this->property->fresh()->description);
        $this->assertSame(1, SecurityEvent::where('event', 'property.description_generated')->count());
    }

    public function test_only_allowed_facts_reach_the_model(): void
    {
        $this->ai->push(ScriptedAiClient::text(self::SUGGESTION));
        $this->describe($this->manager);
        $sent = $this->ai->sent();

        foreach (['Vila Mariana', 'São Paulo', '92 m²', 'Varanda gourmet', 'Piscina', 'Quartos: 3', 'Vagas: 2'] as $allowed) {
            $this->assertStringContainsString($allowed, $sent);
        }

        foreach (['Rua Secreta', '1234', 'ap 81', '04101', '-23.58', 'cofre', 'Sigiloso', '950', 'inventada', 'Rascunho que a pessoa', $this->property->code] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $sent);
        }

        $this->assertSame([], $this->ai->calls[0]['tools']);
    }

    public function test_output_is_cleaned_of_contacts_links_and_markup(): void
    {
        $this->ai->push(ScriptedAiClient::text("## Lindo apê\n**Ótimo** imóvel na Vila Mariana, ligue (11) 98765-4321 ou escreva para dono@exemplo.com.\nVeja https://golpe.example/x e <script>alert(1)</script> agende já sua visita conosco."));

        $this->describe($this->manager)->assertSessionHasNoErrors();
        $text = session()->getOldInput('description');

        foreach (['98765', 'dono@', 'https', 'golpe', '<script', '**', '##'] as $bad) {
            $this->assertStringNotContainsString($bad, $text);
        }

        $this->assertStringContainsString('Ótimo imóvel na Vila Mariana', $text);
        $this->assertLessThanOrEqual(DescribeProperty::MAX_CHARS, mb_strlen(DescribeProperty::clean(str_repeat('palavra ', 1000))));
    }

    public function test_failure_keeps_the_form_and_warns(): void
    {
        $this->ai->push(new AiUnavailableException('fora do ar'));

        $this->describe($this->manager)
            ->assertRedirect(route('app.properties.edit', $this->property))
            ->assertSessionHas('warning')
            ->assertSessionHasInput('description', 'Rascunho que a pessoa estava escrevendo');

        $this->ai->push(ScriptedAiClient::text('ok')); // curta demais: tratada como falha
        $this->describe($this->manager)->assertSessionHas('warning');

        $this->assertSame(0, SecurityEvent::where('event', 'property.description_generated')->count());
    }

    public function test_only_who_edits_the_property_and_never_across_tenants(): void
    {
        $outroCorretor = $this->addMember($this->tenant, Role::Agent);
        $finance = $this->addMember($this->tenant, Role::Finance);
        $other = $this->makeTenant();
        $foreignOwner = $this->addMember($other, Role::Owner);
        $foreignProperty = $this->in(fn () => Property::factory()->create(), $other);

        $this->describe($outroCorretor)->assertForbidden();
        $this->describe($finance)->assertForbidden();
        $this->describe($foreignOwner, tenant: $other)->assertNotFound();
        $this->describe($this->manager, property: $foreignProperty)->assertNotFound();
        $this->actingInTenant($this->manager->user, $this->tenant)->post(route('app.properties.describe', $this->property), $this->form())->assertStatus(405);

        $this->assertSame([], $this->ai->calls);
    }

    public function test_rate_limited_per_user(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->ai->push(ScriptedAiClient::text(self::SUGGESTION));
            $this->describe($this->manager)->assertRedirect();
        }

        $this->describe($this->manager)->assertStatus(429);
        $this->assertCount(5, $this->ai->calls);
    }

    public function test_button_shows_only_when_ai_is_configured(): void
    {
        $edit = fn () => $this->actingInTenant($this->manager->user, $this->tenant)->get(route('app.properties.edit', $this->property));

        $edit()->assertOk()->assertSee('Sugerir descrição com IA')->assertSee(route('app.properties.describe', $this->property), false);

        config(['services.openai.key' => '']);
        $edit()->assertOk()->assertDontSee('Sugerir descrição com IA');
    }
}
