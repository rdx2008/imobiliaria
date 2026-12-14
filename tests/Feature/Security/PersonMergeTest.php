<?php

namespace Tests\Feature\Security;

use App\Actions\LeadWorkflow;
use App\Enums\ConsentPurpose;
use App\Enums\Role;
use App\Models\Lead;
use App\Models\Person;
use App\Models\PersonConsent;
use App\Models\PersonMerge;
use App\Models\Pipeline;
use App\Models\Property;
use App\Models\SecurityEvent;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Fusão de pessoas (S-26): só gestão, só na mesma imobiliária, com confirmação e reversível por 7 dias. */
class PersonMergeTest extends TestCase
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

    private function as(TenantUser $member, ?Tenant $tenant = null): static
    {
        return $this->actingInTenant($member->user, $tenant ?? $this->tenant);
    }

    private function person(array $attributes, ?Tenant $tenant = null): Person
    {
        return $this->in(function () use ($attributes) {
            $person = new Person(array_intersect_key($attributes + ['kind' => ['prospect']], array_flip(['kind', 'name', 'email', 'phone', 'notes', 'source'])));
            $person->setDocument($attributes['document'] ?? null);
            $person->save();

            return $person;
        }, $tenant);
    }

    /** Duplicada com lead, imóvel e consentimento. */
    private function duplicateWithHistory(): array
    {
        $keeper = $this->person(['name' => 'João da Silva', 'phone' => '+5511911110000', 'notes' => 'Prefere ligação']);
        $dup = $this->person(['name' => 'Joao Silva', 'phone' => '+5511922220000', 'email' => 'joao@example.com', 'document' => '12345678909', 'kind' => ['owner'], 'notes' => 'Veio do portal']);

        $ids = $this->in(function () use ($dup) {
            $lead = app(LeadWorkflow::class)->create($this->manager, $dup, [], Pipeline::where('purpose', 'sale')->firstOrFail(), null, null, 'warm', $this->agent, null, distribute: false);
            $property = Property::factory()->create();
            $property->forceFill(['owner_person_id' => $dup->id])->save();

            $consent = new PersonConsent;
            $consent->person_id = $dup->id;
            $consent->purpose = ConsentPurpose::cases()[0];
            $consent->granted_at = now();
            $consent->channel = 'whatsapp';
            $consent->evidence = ['how' => 'teste'];
            $consent->save();

            return [$lead->id, $property->id, $consent->id];
        });

        return [$keeper, $dup, ...$ids];
    }

    private function merge(Person $keeper, Person $dup, array $extra = [], ?TenantUser $as = null)
    {
        return $this->as($as ?? $this->manager)->post(route('app.people.merge', $keeper), $extra + ['com' => $dup->uuid, 'confirm' => '1']);
    }

    public function test_merge_moves_history_fills_blanks_and_never_overwrites(): void
    {
        [$keeper, $dup, $leadId, $propertyId, $consentId] = $this->duplicateWithHistory();

        $this->as($this->manager)->get(route('app.people.merge.preview', [$keeper, 'com' => $dup->uuid]))->assertOk()->assertSee('1 lead(s)');
        $this->merge($keeper, $dup)->assertRedirect(route('app.people.show', $keeper));

        $this->in(function () use ($keeper, $dup, $leadId, $propertyId, $consentId) {
            $fresh = Person::findOrFail($keeper->id);

            $this->assertSame($keeper->id, Lead::findOrFail($leadId)->person_id);
            $this->assertSame($keeper->id, Property::findOrFail($propertyId)->owner_person_id);
            $this->assertSame($keeper->id, PersonConsent::findOrFail($consentId)->person_id);
            $this->assertSame('+5511911110000', $fresh->phone);           // não sobrescreve
            $this->assertSame('joao@example.com', $fresh->email);         // completa o vazio
            $this->assertSame('12345678909', $fresh->document);
            $this->assertEqualsCanonicalizing(['prospect', 'owner'], $fresh->kind);
            $this->assertStringContainsString('Veio do portal', $fresh->notes);
            $this->assertTrue(Person::withTrashed()->findOrFail($dup->id)->trashed());
            $this->assertNull(Person::withTrashed()->findOrFail($dup->id)->phone);
        });

        // Nada pessoal em texto puro no registro da fusão.
        $raw = DB::table('person_merges')->first();
        $this->assertStringNotContainsString('5511922220000', $raw->snapshot.$raw->moved);
        $this->assertSame(1, SecurityEvent::where('event', 'person.merged')->count());
    }

    public function test_undo_restores_both_records_within_seven_days_only(): void
    {
        [$keeper, $dup, $leadId, $propertyId, $consentId] = $this->duplicateWithHistory();
        $this->merge($keeper, $dup);
        $merge = $this->in(fn () => PersonMerge::sole());

        // Lead criado depois da fusão fica com quem ficou.
        $later = $this->in(fn () => app(LeadWorkflow::class)->create($this->manager, Person::findOrFail($keeper->id), [], Pipeline::where('purpose', 'rent')->firstOrFail(), null, null, 'warm', $this->agent, null, distribute: false));

        $this->as($this->manager)->post(route('app.people.merge.undo', $merge))->assertRedirect(route('app.people.duplicates'));

        $this->in(function () use ($keeper, $dup, $leadId, $propertyId, $consentId, $later) {
            $k = Person::findOrFail($keeper->id);
            $d = Person::findOrFail($dup->id);

            $this->assertSame([$dup->id, $dup->id, $dup->id], [Lead::findOrFail($leadId)->person_id, Property::findOrFail($propertyId)->owner_person_id, PersonConsent::findOrFail($consentId)->person_id]);
            $this->assertSame($keeper->id, Lead::findOrFail($later->id)->person_id);
            $this->assertSame(['+5511922220000', 'joao@example.com', '12345678909'], [$d->phone, $d->email, $d->document]);
            $this->assertSame([null, null, ['prospect'], 'Prefere ligação'], [$k->email, $k->document, $k->kind, $k->notes]);
        });

        $this->assertNull(DB::table('person_merges')->value('snapshot'));
        $this->as($this->manager)->post(route('app.people.merge.undo', $merge))->assertSessionHasErrors('merge'); // de novo, não

        // Outra fusão, depois do prazo.
        $this->merge(Person::find($keeper->id) ?? $keeper, $dup)->assertRedirect();
        $second = $this->in(fn () => PersonMerge::whereNull('undone_at')->sole());
        $this->travel(PersonMerge::UNDO_DAYS + 1)->days();
        $this->as($this->manager)->post(route('app.people.merge.undo', $second))->assertSessionHasErrors('merge');
        $this->assertTrue($this->in(fn () => Person::withTrashed()->findOrFail($dup->id)->trashed()));
    }

    public function test_agents_and_finance_cannot_merge_or_see_duplicates(): void
    {
        [$keeper, $dup] = $this->duplicateWithHistory();
        $finance = $this->addMember($this->tenant, Role::Finance);

        foreach ([$this->agent, $finance] as $member) {
            $this->as($member)->get(route('app.people.duplicates'))->assertForbidden();
            $this->as($member)->get(route('app.people.merge.preview', [$keeper, 'com' => $dup->uuid]))->assertForbidden();
            $this->merge($keeper, $dup, as: $member)->assertForbidden();
        }

        $this->assertFalse($this->in(fn () => Person::withTrashed()->findOrFail($dup->id)->trashed()));
    }

    public function test_cross_tenant_same_person_and_unconfirmed_merges_are_refused(): void
    {
        [$keeper, $dup] = $this->duplicateWithHistory();
        $other = $this->makeTenant();
        $foreign = $this->person(['name' => 'João da Silva', 'phone' => '+5511933330000'], $other);
        $otherOwner = $this->addMember($other, Role::Owner);

        $this->merge($keeper, $foreign)->assertNotFound();
        $this->as($this->manager)->get(route('app.people.merge.preview', [$keeper, 'com' => $foreign->uuid]))->assertNotFound();
        $this->merge($keeper, $keeper)->assertSessionHasErrors('com');
        $this->merge($keeper, $dup, ['confirm' => null])->assertSessionHasErrors('confirm');
        // Dono da outra imobiliária tentando unir pessoas desta.
        $this->as($otherOwner, $other)->post(route('app.people.merge', $keeper), ['com' => $dup->uuid, 'confirm' => '1'])->assertNotFound();

        $this->assertSame(0, $this->in(fn () => PersonMerge::count()));
        $this->assertFalse($this->in(fn () => Person::withTrashed()->findOrFail($foreign->id)->trashed(), $other));
    }

    public function test_merge_of_another_tenant_cannot_be_undone_and_duplicates_list_is_scoped(): void
    {
        [$keeper, $dup] = $this->duplicateWithHistory();
        $this->merge($keeper, $dup);
        $merge = $this->in(fn () => PersonMerge::sole());

        $other = $this->makeTenant();
        $otherOwner = $this->addMember($other, Role::Owner);
        $this->person(['name' => 'Maria Souza', 'phone' => '+5511944440000'], $other);
        $this->person(['name' => 'Maria Souza', 'phone' => '+5511955550000'], $other);

        $this->as($otherOwner, $other)->post(route('app.people.merge.undo', $merge))->assertNotFound();
        $this->as($this->manager)->get(route('app.people.duplicates'))->assertOk()->assertDontSee('Maria Souza');
        $this->as($otherOwner, $other)->get(route('app.people.duplicates'))->assertOk()->assertSee('Maria Souza')->assertDontSee('João da Silva');
        $this->assertNull($this->in(fn () => PersonMerge::sole()->undone_at));
    }
}
