<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\Property;
use App\Models\PropertyDocument;
use App\Models\SecurityEvent;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Security\DocumentVault;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

/** Documentos do imóvel: cifrados em disco, só para quem vê dados do proprietário, nunca entre imobiliárias. */
class PropertyDocumentTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\nMATRICULA 12.345 CPF 123.456.789-09 SEGREDO-DO-PROPRIETARIO\n%%EOF\n";

    private Tenant $tenant;

    private TenantUser $manager;

    private TenantUser $captador;

    private TenantUser $outroCorretor;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = $this->makeTenant();
        $this->manager = $this->addMember($this->tenant, Role::Manager);
        $this->captador = $this->addMember($this->tenant, Role::Agent);
        $this->outroCorretor = $this->addMember($this->tenant, Role::Agent);
        $this->property = $this->in(function () {
            $property = Property::factory()->create();
            $property->forceFill(['captured_by_user_id' => $this->captador->user_id])->save();

            return $property;
        });
    }

    private function in(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(CurrentTenant::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    private function as(TenantUser $member, ?Tenant $tenant = null): static
    {
        return $this->actingInTenant($member->user, $tenant ?? $this->tenant);
    }

    private function upload(TenantUser $as, ?UploadedFile $file = null, array $extra = [], ?Property $property = null)
    {
        return $this->as($as)->post(route('app.properties.documents.store', $property ?? $this->property), $extra + [
            'type' => 'matricula',
            'file' => $file ?? $this->file('matricula.pdf', self::PDF),
        ]);
    }

    /** Arquivo de verdade em disco, para o tipo ser detectado pelo conteúdo (finfo) como em produção. */
    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function document(): PropertyDocument
    {
        $this->upload($this->manager)->assertSessionHasNoErrors()->assertRedirect();

        return $this->in(fn () => PropertyDocument::latest('id')->firstOrFail());
    }

    public function test_file_is_encrypted_on_disk_and_downloads_back_intact_and_audited(): void
    {
        $document = $this->document();
        $raw = Storage::disk('local')->get($document->path);

        $this->assertStringNotContainsString('SEGREDO-DO-PROPRIETARIO', $raw);
        $this->assertStringNotContainsString('%PDF', $raw);
        $this->assertSame(strlen(self::PDF) + 28, strlen($raw));

        $response = $this->as($this->manager)->get(route('app.properties.documents.show', [$this->property, $document]));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(self::PDF, $response->getContent());
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(1, SecurityEvent::where('event', 'property.document_downloaded')->count());
        $this->assertSame(1, SecurityEvent::where('event', 'property.document_uploaded')->count());
    }

    public function test_only_who_sees_owner_data_reaches_documents(): void
    {
        $document = $this->document();
        $finance = $this->addMember($this->tenant, Role::Finance);
        $url = route('app.properties.documents.show', [$this->property, $document]);

        $this->as($this->captador)->get($url)->assertOk();
        $this->as($finance)->get($url)->assertOk();
        $this->as($this->outroCorretor)->get($url)->assertForbidden();
        $this->as($this->outroCorretor)->get(route('app.properties.show', $this->property))->assertOk()->assertDontSee('Documentos')->assertDontSee($document->uuid);

        // Enviar e remover: só quem altera o imóvel. O financeiro vê, mas não mexe.
        $this->upload($this->outroCorretor)->assertForbidden();
        $this->upload($finance)->assertForbidden();
        $this->as($finance)->delete($url)->assertForbidden();
        $this->as($this->outroCorretor)->delete($url)->assertForbidden();
        $this->assertSame(1, $this->in(fn () => PropertyDocument::count()));

        $this->upload($this->captador)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->in(fn () => PropertyDocument::count()));
    }

    public function test_other_tenant_and_other_property_cannot_reach_a_document(): void
    {
        $document = $this->document();
        $other = $this->makeTenant();
        $foreignOwner = $this->addMember($other, Role::Owner);
        $foreignProperty = $this->in(fn () => Property::factory()->create(), $other);
        $sibling = $this->in(fn () => Property::factory()->create());

        $this->as($foreignOwner, $other)->get(route('app.properties.documents.show', [$this->property, $document]))->assertNotFound();
        $this->as($foreignOwner, $other)->get(route('app.properties.documents.show', [$foreignProperty, $document]))->assertNotFound();
        $this->as($foreignOwner, $other)->delete(route('app.properties.documents.destroy', [$foreignProperty, $document]))->assertNotFound();
        // Mesmo dentro da imobiliária: documento de um imóvel pela URL de outro.
        $this->as($this->manager)->get(route('app.properties.documents.show', [$sibling, $document]))->assertNotFound();
        $this->upload($this->manager, property: $foreignProperty)->assertNotFound();

        $this->assertNotNull($this->in(fn () => PropertyDocument::find($document->id)));
        $this->assertSame(0, SecurityEvent::where('event', 'property.document_downloaded')->count());
    }

    public function test_disguised_and_oversized_files_are_rejected(): void
    {
        $bad = [
            $this->file('matricula.pdf', '<?php echo "oi"; ?>'),
            $this->file('matricula.pdf', '<html><script>alert(1)</script></html>'),
            $this->file('pagina.html', self::PDF),
            $this->file('arquivo.zip', "PK\x03\x04".random_bytes(200)),
            $this->file('matricula.pdf', "PK\x03\x04".random_bytes(200)),
            $this->file('foto.png', self::PDF),
            $this->file('enorme.pdf', self::PDF.str_repeat('0', 15361 * 1024)),
        ];

        foreach ($bad as $file) {
            $this->upload($this->manager, $file)->assertSessionHasErrors('file');
        }

        $this->upload($this->manager, extra: ['type' => 'contrato'])->assertSessionHasErrors('type');
        $this->assertSame(0, $this->in(fn () => PropertyDocument::count()));
        $this->assertSame([], Storage::disk('local')->allFiles('documents'));
    }

    public function test_tampered_or_swapped_files_do_not_open(): void
    {
        $first = $this->document();
        $second = $this->document();
        $disk = Storage::disk('local');
        $url = fn (PropertyDocument $d) => route('app.properties.documents.show', [$this->property, $d]);

        // Trocar dois arquivos de lugar no disco: a chave e a tag são de cada documento.
        $a = $disk->get($first->path);
        $disk->put($first->path, $disk->get($second->path));
        $this->as($this->manager)->get($url($first))->assertNotFound();

        // Alterar um byte do arquivo.
        $a[40] = $a[40] === 'x' ? 'y' : 'x';
        $disk->put($first->path, $a);
        $this->as($this->manager)->get($url($first))->assertNotFound();

        $this->assertSame(2, SecurityEvent::where('event', 'property.document_unreadable')->count());
        $this->as($this->manager)->get($url($second))->assertOk();
    }

    public function test_delete_removes_the_file_and_paths_never_serialize(): void
    {
        $document = $this->document();
        $path = $document->path;

        $this->assertStringNotContainsString('path', $document->toJson());
        $this->as($this->manager)->delete(route('app.properties.documents.destroy', [$this->property, $document]))->assertRedirect();

        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(0, $this->in(fn () => PropertyDocument::count()));
        $this->assertSame(1, SecurityEvent::where('event', 'property.document_deleted')->count());
    }

    public function test_vault_uses_a_different_key_per_document(): void
    {
        $vault = app(DocumentVault::class);
        $first = $this->document();
        $second = $this->document();

        $this->assertNotSame(Storage::disk('local')->get($first->path), Storage::disk('local')->get($second->path));
        $this->assertSame(self::PDF, $vault->read($first));

        $second->path = $first->path; // tentar ler o arquivo de um com a identidade de outro
        $this->expectException(\RuntimeException::class);
        $vault->read($second);
    }
}
