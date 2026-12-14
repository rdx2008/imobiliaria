<?php

namespace App\Http\Controllers\App;

use App\Enums\ConsentPurpose;
use App\Enums\PersonKind;
use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\SecurityEvent;
use App\Support\Phone;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Pessoas. A lista e a busca já saem filtradas por Person::visibleTo:
 * corretor nunca recebe nomes ou telefones de pessoas fora da sua carteira.
 */
class PersonController extends Controller
{
    public function __construct(private CurrentTenant $context) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Person::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'kind' => ['nullable', Rule::enum(PersonKind::class)],
        ]);

        $people = Person::visibleTo($this->context->membership())
            ->withCount('ownedProperties')
            ->with(['consents' => fn ($q) => $q->whereNull('revoked_at')])
            ->when($filters['q'] ?? null, function (Builder $query, string $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $digits = preg_replace('/\D/', '', $term);
                $query->where(fn ($q) => $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->when(strlen($digits) >= 4, fn ($q) => $q->orWhere('phone', 'like', '%'.$digits.'%')));
            })
            ->when($filters['kind'] ?? null, fn ($q, $kind) => $q->whereJsonContains('kind', $kind))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('app.people.index', [
            'people' => $people,
            'filters' => $filters,
            'isAgent' => $this->context->membership()->hasRole(\App\Enums\Role::Agent),
            'canMerge' => $this->context->membership()->hasRole(\App\Enums\Role::Owner, \App\Enums\Role::Manager),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', Person::class);

        return view('app.people.form', ['person' => new Person(['kind' => [PersonKind::Owner->value]])]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Person::class);

        $data = $this->validated($request);

        $person = new Person($data['attributes']);
        $person->created_by_user_id = $request->user()->id;
        $person->setDocument($data['document']);
        $person->save();

        if ($data['consent_contact']) {
            app(PersonConsentController::class)->grant($person, ConsentPurpose::Contact, 'presencial', $request);
        }

        return redirect()->route('app.people.show', $person)->with('status', $person->name.' cadastrado(a).');
    }

    public function show(Person $person): View
    {
        Gate::authorize('view', $person);

        $person->load(['consents.recordedBy', 'createdBy', 'ownedProperties.type']);

        return view('app.people.show', [
            'person' => $person,
            'canUpdate' => Gate::allows('update', $person),
            'canDelete' => Gate::allows('delete', $person),
        ]);
    }

    public function edit(Person $person): View
    {
        Gate::authorize('update', $person);

        return view('app.people.form', ['person' => $person]);
    }

    public function update(Request $request, Person $person): RedirectResponse
    {
        Gate::authorize('update', $person);

        $data = $this->validated($request, $person);

        $person->fill($data['attributes']);

        // Documento é só de escrita: campo vazio mantém o atual.
        if ($data['document'] !== null && $data['document'] !== '') {
            $person->setDocument($data['document']);
        }

        $person->save();

        return redirect()->route('app.people.show', $person)->with('status', 'Cadastro atualizado.');
    }

    public function destroy(Person $person): RedirectResponse
    {
        Gate::authorize('delete', $person);

        // Libera o telefone para um novo cadastro e registra a exclusão.
        $person->phone = null;
        $person->save();
        $person->delete();

        SecurityEvent::record('person.deleted', null, ['person' => $person->uuid]);

        return redirect()->route('app.people.index')->with('status', 'Pessoa excluída.');
    }

    /** @return array{attributes: array, document: ?string, consent_contact: bool} */
    private function validated(Request $request, ?Person $person = null): array
    {
        $request->merge(['phone' => Phone::normalize($request->input('phone'))]);

        $v = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'kind' => ['required', 'array', 'min:1'],
            'kind.*' => [Rule::enum(PersonKind::class)],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => [
                'nullable', 'string', 'regex:/^\+55\d{10,11}$/',
                Rule::unique('people', 'phone')->where('tenant_id', $this->context->id())->ignore($person?->id),
            ],
            'document' => ['nullable', 'string', 'regex:/^[\d.\-\/ ]{11,18}$/'],
            'birth_date' => ['nullable', 'date', 'before:today', 'after:1900-01-01'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'source' => ['nullable', 'string', 'max:40'],
            'consent_contact' => ['nullable', 'boolean'],
        ], [
            'phone.regex' => 'Informe um telefone brasileiro com DDD.',
            'phone.unique' => 'Já existe uma pessoa com este telefone.',
            'document.regex' => 'Informe um CPF ou CNPJ válido.',
        ]);

        if (! empty($v['document'])) {
            $digits = preg_replace('/\D/', '', $v['document']);

            if (! in_array(strlen($digits), [11, 14], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['document' => 'Informe um CPF (11 dígitos) ou CNPJ (14 dígitos).']);
            }
        }

        return [
            'attributes' => [
                'name' => trim($v['name']),
                'kind' => array_values(array_unique($v['kind'])),
                'email' => isset($v['email']) ? mb_strtolower($v['email']) : null,
                'phone' => $v['phone'] ?? null,
                'birth_date' => $v['birth_date'] ?? null,
                'notes' => $v['notes'] ?? null,
                'source' => $v['source'] ?? null,
            ],
            'document' => $v['document'] ?? null,
            'consent_contact' => $request->boolean('consent_contact'),
        ];
    }
}
