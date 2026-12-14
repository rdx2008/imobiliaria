<?php

namespace Tests\Feature\Security;

use App\Enums\PropertyStatus;
use App\Enums\Role;
use App\Models\Person;
use App\Models\Property;
use App\Models\PropertyPhoto;
use App\Models\PropertyType;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class PropertySecurityTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Tenant $tenant;

    private TenantUser $owner;

    private TenantUser $manager;

    private TenantUser $agent;

    private TenantUser $otherAgent;

    private TenantUser $finance;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->tenant = $this->makeTenant();
        $this->owner = $this->addMember($this->tenant, Role::Owner);
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->agent = $this->addMember($this->tenant, Role::Agent);
        $this->otherAgent = $this->addMember($this->tenant, Role::Agent);
        $this->finance = $this->addMember($this->tenant, Role::Finance);
    }

    private function property(Tenant $tenant, ?TenantUser $captor = null, array $attributes = []): Property
    {
        return app(CurrentTenant::class)->runAs($tenant, function () use ($captor, $attributes) {
            $property = Property::factory()->make($attributes);
            $property->captured_by_user_id = $captor?->user_id;
            $property->save();

            return $property;
        });
    }

    private function raw(Property $property): object
    {
        return DB::table('properties')->where('id', $property->id)->first();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Apartamento de teste no centro',
            'purpose' => 'sale',
            'type_id' => PropertyType::where('code', 'apartamento')->value('id'),
            'sale_price' => '750.000,00',
            'address' => ['neighborhood' => 'Centro', 'city' => 'Curitiba', 'state' => 'PR'],
            'show_address_level' => 'neighborhood',
        ], $overrides);
    }

    /** JPEG válido com EXIF (fabricante do aparelho) e um payload PHP anexado ao final. */
    private function jpegWithExifAndPayload(): UploadedFile
    {
        $img = imagecreatetruecolor(800, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 120, 200));
        ob_start();
        imagejpeg($img);
        $jpeg = ob_get_clean();

        $tiff = "II*\0".pack('V', 8).pack('v', 1)
            .pack('vvVV', 0x010F, 2, 9, 26)
            .pack('V', 0)."SpyPhone\0";
        $app1 = "\xFF\xE1".pack('n', strlen("Exif\0\0".$tiff) + 2)."Exif\0\0".$tiff;

        $bytes = substr($jpeg, 0, 2).$app1.substr($jpeg, 2).'<?php system($_GET["c"]); ?>';

        $path = tempnam(sys_get_temp_dir(), 'img').'.jpg';
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'casa.jpg', 'image/jpeg', null, true);
    }

    // ------------------------------------------------------------------ isolamento

    public function test_property_of_another_tenant_is_not_found_on_every_route(): void
    {
        $other = $this->makeTenant();
        $foreign = $this->property($other, $this->addMember($other, Role::Owner));

        $as = fn () => $this->actingInTenant($this->owner->user, $this->tenant, passwordConfirmed: true);

        $as()->get(route('app.properties.show', $foreign))->assertNotFound();
        $as()->get(route('app.properties.edit', $foreign))->assertNotFound();
        $as()->patch(route('app.properties.update', $foreign), $this->payload())->assertNotFound();
        $as()->post(route('app.properties.status', $foreign), ['action' => 'publish'])->assertNotFound();
        $as()->post(route('app.properties.photos.store', $foreign), ['photos' => [$this->jpegWithExifAndPayload()]])->assertNotFound();
        $as()->delete(route('app.properties.destroy', $foreign))->assertNotFound();

        $this->assertNull($this->raw($foreign)->deleted_at);
        $this->assertSame('draft', $this->raw($foreign)->status);
    }

    public function test_listing_never_shows_other_tenant_properties(): void
    {
        $other = $this->makeTenant();
        $this->property($other, null, ['title' => 'Imóvel secreto da concorrência']);
        $this->property($this->tenant, $this->agent, ['title' => 'Imóvel da casa']);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->get(route('app.properties.index'))
            ->assertOk()
            ->assertSee('Imóvel da casa')
            ->assertDontSee('Imóvel secreto da concorrência');
    }

    // ------------------------------------------------------------------ papéis

    public function test_agent_edits_only_properties_they_captured(): void
    {
        $mine = $this->property($this->tenant, $this->agent);
        $theirs = $this->property($this->tenant, $this->otherAgent);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->patch(route('app.properties.update', $theirs), $this->payload(['title' => 'Tentativa de alteração']))
            ->assertForbidden();

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.properties.status', $theirs), ['action' => 'publish'])
            ->assertForbidden();

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->patch(route('app.properties.update', $mine), $this->payload(['title' => 'Título novo do meu imóvel']))
            ->assertRedirect(route('app.properties.show', $mine));

        $this->assertNotSame('Tentativa de alteração', $this->raw($theirs)->title);
        $this->assertSame('Título novo do meu imóvel', $this->raw($mine)->title);
    }

    public function test_agent_cannot_set_captor_commission_highlight_or_protected_columns(): void
    {
        $other = $this->makeTenant();

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.properties.store'), $this->payload([
                'captured_by' => $this->otherAgent->uuid,
                'commission_percent' => 50,
                'highlight' => 1,
                // Colunas fora do formulário: devem ser ignoradas.
                'tenant_id' => $other->id,
                'status' => 'available',
                'code' => 'HACK01',
                'captured_by_user_id' => $this->otherAgent->user_id,
            ]))
            ->assertRedirect();

        $row = DB::table('properties')->latest('id')->first();

        $this->assertSame($this->tenant->id, $row->tenant_id);
        $this->assertSame($this->agent->user_id, $row->captured_by_user_id);
        $this->assertNull($row->commission_percent);
        $this->assertSame(0, (int) $row->highlight);
        $this->assertSame('draft', $row->status);
        $this->assertSame('AP0001', $row->code);
    }

    public function test_manager_sets_captor_and_commission(): void
    {
        $this->actingInTenant($this->manager->user, $this->tenant)
            ->post(route('app.properties.store'), $this->payload([
                'captured_by' => $this->agent->uuid,
                'commission_percent' => 5.5,
                'highlight' => 1,
            ]))
            ->assertRedirect();

        $row = DB::table('properties')->latest('id')->first();

        $this->assertSame($this->agent->user_id, $row->captured_by_user_id);
        $this->assertEquals(5.5, $row->commission_percent);
        $this->assertSame(1, (int) $row->highlight);
    }

    public function test_privileged_fields_only_render_for_owner_and_manager(): void
    {
        $property = $this->property($this->tenant, $this->agent);

        $this->actingInTenant($this->manager->user, $this->tenant)->get(route('app.properties.create'))
            ->assertOk()->assertSee('Captador')->assertSee('Comissão');
        $this->actingInTenant($this->manager->user, $this->tenant)->get(route('app.properties.edit', $property))
            ->assertOk()->assertSee($this->agent->user->name);

        $this->actingInTenant($this->agent->user, $this->tenant)->get(route('app.properties.edit', $property))
            ->assertOk()->assertDontSee('Comissão')->assertDontSee('name="captured_by"', false);
    }

    public function test_manager_cannot_assign_captor_from_another_tenant(): void
    {
        $other = $this->makeTenant();
        $foreignAgent = $this->addMember($other, Role::Agent);

        $this->actingInTenant($this->manager->user, $this->tenant)
            ->post(route('app.properties.store'), $this->payload(['captured_by' => $foreignAgent->uuid]))
            ->assertSessionHasErrors('captured_by');

        $this->assertSame(0, DB::table('properties')->count());
    }

    public function test_finance_reads_but_cannot_create(): void
    {
        $this->actingInTenant($this->finance->user, $this->tenant)->get(route('app.properties.index'))->assertOk();
        $this->actingInTenant($this->finance->user, $this->tenant)->get(route('app.properties.create'))->assertForbidden();
        $this->actingInTenant($this->finance->user, $this->tenant)->post(route('app.properties.store'), $this->payload())->assertForbidden();
    }

    public function test_only_owner_and_manager_archive_or_delete(): void
    {
        $mine = $this->property($this->tenant, $this->agent);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.properties.status', $mine), ['action' => 'archive'])
            ->assertForbidden();

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->delete(route('app.properties.destroy', $mine))
            ->assertForbidden();

        $this->assertNull($this->raw($mine)->deleted_at);

        $this->actingInTenant($this->manager->user, $this->tenant)
            ->delete(route('app.properties.destroy', $mine))
            ->assertRedirect(route('app.properties.index'));

        $this->assertNotNull($this->raw($mine)->deleted_at);
    }

    // ------------------------------------------------------------------ estados e preço

    public function test_status_machine_rejects_invalid_transitions_and_incomplete_publication(): void
    {
        $property = $this->property($this->tenant, $this->agent, ['sale_price_cents' => null]);
        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);

        $as()->post(route('app.properties.status', $property), ['action' => 'sell'])->assertSessionHasErrors('status');
        $as()->post(route('app.properties.status', $property), ['action' => 'publish'])->assertSessionHasErrors('status');
        $as()->post(route('app.properties.status', $property), ['action' => 'teleport'])->assertSessionHasErrors('action');

        $this->assertSame('draft', $this->raw($property)->status);

        DB::table('properties')->where('id', $property->id)->update(['sale_price_cents' => 50000000]);

        $as()->post(route('app.properties.status', $property), ['action' => 'publish'])->assertSessionHasNoErrors();
        $this->assertSame(PropertyStatus::Available->value, $this->raw($property)->status);
    }

    public function test_price_changes_are_recorded_with_author_and_reason(): void
    {
        $property = $this->property($this->tenant, $this->agent, ['sale_price_cents' => 80000000]);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->patch(route('app.properties.update', $property), $this->payload([
                'sale_price' => '720.000,00',
                'price_change_reason' => 'Proprietário aceitou reduzir',
            ]))
            ->assertRedirect();

        $entry = DB::table('property_price_history')->where('property_id', $property->id)->latest('id')->first();

        $this->assertSame(80000000, (int) $entry->old_cents);
        $this->assertSame(72000000, (int) $entry->new_cents);
        $this->assertSame($this->agent->user_id, $entry->changed_by);
        $this->assertSame('Proprietário aceitou reduzir', $entry->reason);
    }

    // ------------------------------------------------------------------ proprietário

    public function test_owner_person_must_be_visible_to_the_agent_and_in_the_same_tenant(): void
    {
        $other = $this->makeTenant();
        $context = app(CurrentTenant::class);

        $hidden = $context->runAs($this->tenant, fn () => tap(Person::factory()->make(), fn ($p) => $p->forceFill(['created_by_user_id' => $this->owner->user_id])->save()));
        $foreign = $context->runAs($other, fn () => Person::factory()->create());

        foreach ([$hidden, $foreign] as $person) {
            $this->actingInTenant($this->agent->user, $this->tenant)
                ->post(route('app.properties.store'), $this->payload(['owner_person' => $person->uuid]))
                ->assertSessionHasErrors('owner_person');
        }

        $this->assertSame(0, DB::table('properties')->count());
    }

    public function test_owner_contact_and_keys_are_hidden_from_agents_who_did_not_capture(): void
    {
        $person = app(CurrentTenant::class)->runAs($this->tenant, fn () => Person::factory()->create(['name' => 'Proprietária Sigilosa']));
        $property = $this->property($this->tenant, $this->owner, ['keys_location' => 'Portaria, envelope 12']);
        DB::table('properties')->where('id', $property->id)->update(['owner_person_id' => $person->id]);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->get(route('app.properties.show', $property))
            ->assertOk()
            ->assertDontSee('Proprietária Sigilosa')
            ->assertDontSee('envelope 12');

        $this->actingInTenant($this->manager->user, $this->tenant)
            ->get(route('app.properties.show', $property))
            ->assertSee('Proprietária Sigilosa')
            ->assertSee('envelope 12');
    }

    // ------------------------------------------------------------------ fotos

    public function test_uploaded_photo_is_reencoded_without_exif_or_appended_payload(): void
    {
        $property = $this->property($this->tenant, $this->agent);
        $upload = $this->jpegWithExifAndPayload();

        $this->assertSame('SpyPhone', @exif_read_data($upload->getPathname())['Make'] ?? null, 'O arquivo de teste precisa ter EXIF.');

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.properties.photos.store', $property), ['photos' => [$upload]])
            ->assertSessionHasNoErrors();

        $photo = DB::table('property_photos')->where('property_id', $property->id)->first();

        $this->assertSame('ready', $photo->status);
        $this->assertNull($photo->original_path);
        $this->assertSame(1, (int) $photo->is_cover);
        $this->assertStringStartsWith('tenants/'.$this->tenant->uuid.'/', $photo->path);

        $stored = Storage::disk('local')->get($photo->path);
        $this->assertStringNotContainsString('SpyPhone', $stored);
        $this->assertStringNotContainsString('<?php', $stored);
        $this->assertStringNotContainsString('Exif', $stored);

        // Original apagado: nada fica além da foto final e da miniatura.
        $this->assertCount(2, Storage::disk('local')->allFiles('tenants/'.$this->tenant->uuid));
    }

    public function test_non_image_disguised_as_jpeg_is_rejected(): void
    {
        $property = $this->property($this->tenant, $this->agent);
        $path = tempnam(sys_get_temp_dir(), 'php');
        file_put_contents($path, '<?php echo "pwned";');

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.properties.photos.store', $property), ['photos' => [new UploadedFile($path, 'foto.jpg', 'image/jpeg', null, true)]])
            ->assertSessionHasErrors('photos.0');

        $this->assertSame(0, DB::table('property_photos')->count());
    }

    public function test_photo_must_belong_to_the_property_in_the_url(): void
    {
        $a = $this->property($this->tenant, $this->agent);
        $b = $this->property($this->tenant, $this->agent);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.properties.photos.store', $a), ['photos' => [$this->jpegWithExifAndPayload()]]);

        $photo = app(CurrentTenant::class)->runAs($this->tenant, fn () => PropertyPhoto::firstOrFail());

        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);

        $as()->get(route('app.properties.photos.show', [$a, $photo, 'thumb']))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $as()->get(route('app.properties.photos.show', [$b, $photo, 'thumb']))->assertNotFound();
        $as()->delete(route('app.properties.photos.destroy', [$b, $photo]))->assertNotFound();

        $this->assertSame(1, DB::table('property_photos')->count());
    }

    public function test_photos_of_another_tenant_and_guest_access_are_blocked(): void
    {
        $property = $this->property($this->tenant, $this->agent);

        $this->actingInTenant($this->agent->user, $this->tenant)
            ->post(route('app.properties.photos.store', $property), ['photos' => [$this->jpegWithExifAndPayload()]]);

        $photo = app(CurrentTenant::class)->runAs($this->tenant, fn () => PropertyPhoto::firstOrFail());
        $url = route('app.properties.photos.show', [$property, $photo, 'large']);

        $other = $this->makeTenant();
        $stranger = $this->addMember($other, Role::Owner);

        $this->actingInTenant($stranger->user, $other)->get($url)->assertNotFound();

        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));
    }

    public function test_other_agent_cannot_upload_or_remove_photos(): void
    {
        $property = $this->property($this->tenant, $this->agent);

        $this->actingInTenant($this->otherAgent->user, $this->tenant)
            ->post(route('app.properties.photos.store', $property), ['photos' => [$this->jpegWithExifAndPayload()]])
            ->assertForbidden();

        $this->assertSame(0, DB::table('property_photos')->count());
    }

    public function test_codes_are_sequential_per_tenant_and_prefixed_by_type(): void
    {
        $as = fn () => $this->actingInTenant($this->agent->user, $this->tenant);

        $as()->post(route('app.properties.store'), $this->payload());
        $as()->post(route('app.properties.store'), $this->payload(['type_id' => PropertyType::where('code', 'casa')->value('id')]));

        $other = $this->makeTenant();
        $otherOwner = $this->addMember($other, Role::Owner);
        $this->actingInTenant($otherOwner->user, $other)->post(route('app.properties.store'), $this->payload());

        $this->assertSame(['AP0001', 'CA0002'], DB::table('properties')->where('tenant_id', $this->tenant->id)->orderBy('id')->pluck('code')->all());
        $this->assertSame(['AP0001'], DB::table('properties')->where('tenant_id', $other->id)->pluck('code')->all());
    }
}
