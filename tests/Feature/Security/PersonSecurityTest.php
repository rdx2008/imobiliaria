<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\Person;
use App\Models\PersonConsent;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class PersonSecurityTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private TenantUser $owner;

    private TenantUser $agent;

    private TenantUser $otherAgent;

    private TenantUser $finance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->makeTenant();
        $this->owner = $this->addMember($this->tenant, Role::Owner);
        $this->agent = $this->addMember($this->tenant, Role::Agent);
        $this->otherAgent = $this->addMember($this->tenant, Role::Agent);
        $this->finance = $this->addMember($this->tenant, Role::Finance);
    }

    private function person(TenantUser $creator, array $attributes = [], ?Tenant $tenant = null): Person
    {
        return app(CurrentTenant::class)->runAs($tenant ?? $this->tenant, function () use ($creator, $attributes) {
            $person = Person::factory()->make($attributes);
            $person->created_by_user_id = $creator->user_id;
            $person->save();

            return $person;
        });
    }

    public function test_agent_sees_only_own_people_and_owners_of_captured_properties(): void
    {
        $mine = $this->person($this->agent, ['name' => 'Cliente da corretora']);
        $colleague = $this->person($this->otherAgent, ['name' => 'Cliente do colega']);
        $ownerOfMyListing = $this->person($this->owner, ['name' => 'Dono do imóvel que captei']);

        app(CurrentTenant::class)->runAs($this->tenant, function () use ($ownerOfMyListing) {
            $property = Property::factory()->make();
            $property->captured_by_user_id = $this->agent->user_id;
            $property->owner_person_id = $ownerOfMyListing->id;
            $property->save();
        });

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->get(route('app.people.index'))
            ->assertOk()
            ->assertSee('Cliente da corretora')
            ->assertSee('Dono do imóvel que captei')
            ->assertDontSee('Cliente do colega');

        // Busca também respeita a carteira.
        $this->actingInTenant($this->agent->user, $this->tenant)
            ->get(route('app.people.index', ['q' => 'colega']))
            ->assertDontSee('Cliente do colega');

        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.people.show', $colleague))->assertNotFound();
        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.people.edit', $colleague))->assertNotFound();
        $this->actingInTenant($this->agent->user, $this->tenant)->patch(route('app.people.update', $colleague), ['name' => 'X Y', 'kind' => ['owner']])->assertNotFound();
        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.people.show', $mine))->assertOk();
    }

    public function test_person_of_another_tenant_is_not_found(): void
    {
        $other = $this->makeTenant();
        $foreign = $this->person($this->addMember($other, Role::Owner), [], $other);

        $as = fn () => $this->actingInTenant($this->owner->user, $this->tenant);

        $as()->get(route('app.people.show', $foreign))->assertNotFound();
        $as()->patch(route('app.people.update', $foreign), ['name' => 'Invasor', 'kind' => ['owner']])->assertNotFound();
        $as()->post(route('app.people.consents.store', $foreign), ['purpose' => 'contact', 'channel' => 'presencial'])->assertNotFound();
        $as()->delete(route('app.people.destroy', $foreign))->assertNotFound();

        $this->assertNotSame('Invasor', DB::table('people')->where('id', $foreign->id)->value('name'));
    }

    public function test_document_is_encrypted_at_rest_masked_on_screen_and_write_only(): void
    {
        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.people.store'), [
                'name' => 'Maria Documento',
                'kind' => ['owner'],
                'phone' => '(11) 91234-5678',
                'document' => '123.456.789-09',
            ])
            ->assertRedirect();

        $raw = DB::table('people')->where('name', 'Maria Documento')->first();

        $this->assertStringNotContainsString('12345678909', $raw->document);
        $this->assertSame('8909', $raw->document_last4);
        $this->assertSame('+5511912345678', $raw->phone);

        $person = app(CurrentTenant::class)->runAs($this->tenant, fn () => Person::where('uuid', $raw->uuid)->firstOrFail());
        $this->assertSame('12345678909', $person->document);

        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.people.show', $person))
            ->assertSee('89-09')->assertDontSee('12345678909')->assertDontSee('123.456.789');

        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.people.edit', $person))
            ->assertDontSee('12345678909')->assertDontSee('123.456.789');

        // Campo vazio na edição mantém o documento atual.
        $this->actingInTenant($this->agent->user, $this->tenant)
            ->patch(route('app.people.update', $person), ['name' => 'Maria Documento', 'kind' => ['owner'], 'document' => ''])
            ->assertRedirect();

        $this->assertSame('8909', DB::table('people')->where('id', $person->id)->value('document_last4'));
    }

    public function test_phone_is_unique_per_tenant_only(): void
    {
        $this->person($this->owner, ['phone' => '+5511999990000']);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.people.store'), ['name' => 'Duplicada', 'kind' => ['prospect'], 'phone' => '11 99999-0000'])
            ->assertSessionHasErrors('phone');

        $other = $this->makeTenant();
        $otherOwner = $this->addMember($other, Role::Owner);

        $this->actingInTenant($otherOwner->user, $other)
            ->post(route('app.people.store'), ['name' => 'Mesma pessoa em outra imobiliária', 'kind' => ['prospect'], 'phone' => '11 99999-0000'])
            ->assertSessionHasNoErrors();
    }

    public function test_consents_keep_evidence_and_are_revoked_not_deleted(): void
    {
        $person = $this->person($this->agent);
        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);

        $as()->post(route('app.people.consents.store', $person), ['purpose' => 'marketing', 'channel' => 'whatsapp', 'note' => 'Pediu ofertas'])
            ->assertSessionHasNoErrors();

        $as()->post(route('app.people.consents.store', $person), ['purpose' => 'marketing', 'channel' => 'email'])
            ->assertSessionHasErrors('purpose');

        $row = DB::table('person_consents')->where('person_id', $person->id)->first();
        $evidence = json_decode($row->evidence, true);

        $this->assertSame($this->agent->user_id, $row->recorded_by_user_id);
        $this->assertSame('Pediu ofertas', $evidence['note']);
        $this->assertArrayHasKey('ip', $evidence);

        $consent = app(CurrentTenant::class)->runAs($this->tenant, fn () => PersonConsent::where('uuid', $row->uuid)->firstOrFail());

        $as()->patch(route('app.people.consents.revoke', [$person, $consent]))->assertRedirect();
        $this->assertNotNull(DB::table('person_consents')->where('id', $row->id)->value('revoked_at'));

        // Revogar de novo não é permitido.
        $as()->patch(route('app.people.consents.revoke', [$person, $consent]))->assertStatus(422);

        // O registro é imutável no model.
        $fresh = app(CurrentTenant::class)->runAs($this->tenant, fn () => PersonConsent::findOrFail($row->id));
        $this->expectException(LogicException::class);
        $fresh->delete();
    }

    public function test_consent_must_belong_to_the_person_in_the_url(): void
    {
        $a = $this->person($this->agent);
        $b = $this->person($this->agent);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.people.consents.store', $a), ['purpose' => 'contact', 'channel' => 'presencial']);

        $consent = app(CurrentTenant::class)->runAs($this->tenant, fn () => PersonConsent::firstOrFail());

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->patch(route('app.people.consents.revoke', [$b, $consent]))
            ->assertNotFound();

        $this->assertNull(DB::table('person_consents')->value('revoked_at'));
    }

    public function test_finance_reads_but_cannot_change_and_agent_cannot_delete(): void
    {
        $person = $this->person($this->owner);

        $this->actingInTenant($this->finance->user, $this->tenant)->get(route('app.people.show', $person))->assertOk();
        $this->actingInTenant($this->finance->user, $this->tenant)->patch(route('app.people.update', $person), ['name' => 'Alterado', 'kind' => ['owner']])->assertForbidden();
        $this->actingInTenant($this->finance->user, $this->tenant)->post(route('app.people.store'), ['name' => 'Nova', 'kind' => ['owner']])->assertForbidden();

        $own = $this->person($this->agent);
        $this->actingInTenant($this->agent->user, $this->tenant)->delete(route('app.people.destroy', $own))->assertForbidden();
        $this->assertNull(DB::table('people')->where('id', $own->id)->value('deleted_at'));
    }

    public function test_names_and_notes_are_escaped(): void
    {
        $person = $this->person($this->agent, ['name' => '<script>alert(1)</script>Ana', 'notes' => '<img src=x onerror=alert(2)>']);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->get(route('app.people.show', $person))
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertDontSee('<img src=x onerror=alert(2)>', false)
            ->assertSee('&lt;script&gt;', false);
    }

    public function test_created_by_cannot_be_forged(): void
    {
        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.people.store'), ['name' => 'Forjada', 'kind' => ['owner'], 'created_by_user_id' => $this->otherAgent->user_id, 'tenant_id' => 999]);

        $row = DB::table('people')->where('name', 'Forjada')->first();

        $this->assertSame($this->agent->user_id, $row->created_by_user_id);
        $this->assertSame($this->tenant->id, $row->tenant_id);
    }
}
