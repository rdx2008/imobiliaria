<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyDocument;
use App\Models\SecurityEvent;
use App\Support\Security\DocumentVault;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Documentos do imóvel (matrícula, IPTU...): dado pessoal sensível do proprietário.
 *
 * - Ver e baixar: quem pode ver os dados do proprietário (dono, gestor,
 *   financeiro e o corretor captador). Enviar e remover: quem pode alterar o imóvel.
 * - O documento precisa pertencer ao imóvel da URL (scopeBindings).
 * - Arquivo cifrado em disco (DocumentVault); sai só por esta rota, sempre
 *   como download, sem cache, e cada download fica na auditoria.
 */
class PropertyDocumentController extends Controller
{
    public function store(Request $request, Property $property, DocumentVault $vault): RedirectResponse
    {
        Gate::authorize('update', $property);
        abort_unless(Gate::allows('viewOwner', $property), 403);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(PropertyDocument::TYPES))],
            'title' => ['nullable', 'string', 'max:120'],
            'expires_at' => ['nullable', 'date', 'after:today', 'before:+30 years'],
            // O tipo é conferido logo abaixo, sobre os bytes lidos (e não pelas regras
            // mimes/mimetypes), para que a recusa não dependa de o arquivo poder ser reaberto.
            'file' => ['required', 'file', 'max:15360'],
        ], ['file.max' => 'O documento pode ter no máximo 15 MB.']);

        $file = $request->file('file');
        // Leitura pode falhar (por exemplo, antivírus do servidor bloqueando o arquivo): vira recusa, não erro.
        $plain = (string) @file_get_contents($file->getPathname());
        // Tipo pelo conteúdo que será guardado, nunca pelo que o cliente declarou.
        // Se o finfo falhar, $mime fica vazio e o arquivo é recusado.
        $mime = (string) @(new \finfo(FILEINFO_MIME_TYPE))->buffer($plain);
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $expected = PropertyDocument::MIMES[$mime] ?? null;

        $valid = $expected !== null
            // extensão coerente com o conteúdo (jpeg é o mesmo que jpg)
            && ($extension === $expected || ($expected === 'jpg' && $extension === 'jpeg'))
            // o PDF precisa começar como PDF: barra arquivo disfarçado que engane o finfo
            && ($mime !== 'application/pdf' || str_starts_with(ltrim(substr($plain, 0, 1024)), '%PDF-'));

        if (! $valid) {
            throw ValidationException::withMessages(['file' => 'Envie PDF, JPG ou PNG.']);
        }

        if (PropertyDocument::where('property_id', $property->id)->count() >= PropertyDocument::MAX_PER_PROPERTY) {
            throw ValidationException::withMessages(['file' => 'Limite de '.PropertyDocument::MAX_PER_PROPERTY.' documentos por imóvel.']);
        }

        $document = new PropertyDocument;
        $document->uuid = (string) Str::uuid();
        $document->tenant_id = $property->tenant_id;
        $document->property_id = $property->id;
        $document->type = $data['type'];
        $document->title = ($data['title'] ?? null) ?: PropertyDocument::TYPES[$data['type']];
        $document->mime = $mime;
        $document->size_bytes = strlen($plain);
        $document->sha256 = hash('sha256', $plain);
        $document->expires_at = $data['expires_at'] ?? null;
        $document->uploaded_by_user_id = $request->user()->id;
        $document->path = $vault->store($document, $plain);

        try {
            $document->save();
        } catch (\Throwable $e) {
            $vault->delete($document);

            throw $e;
        }

        SecurityEvent::record('property.document_uploaded', null, ['property' => $property->uuid, 'document' => $document->uuid, 'type' => $document->type]);

        return back()->with('status', 'Documento guardado com criptografia.');
    }

    public function show(Property $property, PropertyDocument $document, DocumentVault $vault): Response
    {
        Gate::authorize('view', $property);
        abort_unless(Gate::allows('viewOwner', $property), 403);

        try {
            $plain = $vault->read($document);
        } catch (RuntimeException) {
            SecurityEvent::record('property.document_unreadable', null, ['document' => $document->uuid]);
            abort(404);
        }

        SecurityEvent::record('property.document_downloaded', null, ['property' => $property->uuid, 'document' => $document->uuid]);

        $extension = PropertyDocument::MIMES[$document->mime] ?? 'bin';

        return response($plain, 200, [
            'Content-Type' => isset(PropertyDocument::MIMES[$document->mime]) ? $document->mime : 'application/octet-stream',
            // Sempre download: PDF aberto no navegador pode executar conteúdo ativo.
            'Content-Disposition' => 'attachment; filename="'.$property->code.'-'.$document->type.'.'.$extension.'"',
            'Content-Length' => (string) strlen($plain),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function destroy(Property $property, PropertyDocument $document, DocumentVault $vault): RedirectResponse
    {
        Gate::authorize('update', $property);
        abort_unless(Gate::allows('viewOwner', $property), 403);

        DB::transaction(function () use ($property, $document) {
            SecurityEvent::record('property.document_deleted', null, ['property' => $property->uuid, 'document' => $document->uuid, 'type' => $document->type]);
            $document->delete();
        });

        $vault->delete($document);

        return back()->with('status', 'Documento removido.');
    }
}
