<?php

namespace App\Http\Controllers\App;

use App\Actions\MergePeople;
use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\PersonMerge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Duplicadas e fusão de pessoas. Só dono e gestor (papel exigido na rota),
 * que já enxergam todas as pessoas da imobiliária. Pessoas e fusões são
 * resolvidas por UUID dentro do tenant: de outra imobiliária = 404.
 */
class PersonMergeController extends Controller
{
    public function __construct(private MergePeople $merger) {}

    public function index(): View
    {
        return view('app.people.duplicates', [
            'pairs' => $this->merger->candidates(),
            'merges' => PersonMerge::with(['keeper:id,uuid,name,deleted_at', 'merged:id,uuid,name', 'mergedBy:id,name'])
                ->latest('id')->limit(20)->get(),
        ]);
    }

    /** Tela de confirmação: mostra o que vai mudar antes de unir. */
    public function preview(Request $request, Person $person): View
    {
        $other = $this->other($request, $person);

        return view('app.people.merge', [
            'keeper' => $person,
            'merged' => $other,
            'counts' => $this->merger->preview($person, $other),
        ]);
    }

    public function store(Request $request, Person $person): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Marque a confirmação para unir as fichas.']);

        $merge = $this->merger->merge($person, $this->other($request, $person), $request->user()->id);

        return redirect()->route('app.people.show', $person)
            ->with('status', 'Fichas unidas. Dá para desfazer em Pessoas › Duplicadas por '.PersonMerge::UNDO_DAYS.' dias.')
            ->with('merge', $merge->uuid);
    }

    public function undo(Request $request, PersonMerge $merge): RedirectResponse
    {
        $this->merger->undo($merge, $request->user()->id);

        return redirect()->route('app.people.duplicates')->with('status', 'Fusão desfeita. As duas fichas voltaram a existir.');
    }

    private function other(Request $request, Person $person): Person
    {
        $uuid = $request->validate(['com' => ['required', 'uuid']])['com'];
        $other = Person::where('uuid', $uuid)->first(); // escopo do tenant: de fora = null

        if (! $other) {
            abort(404);
        }

        if ($other->is($person)) {
            throw ValidationException::withMessages(['com' => 'Escolha duas pessoas diferentes.']);
        }

        return $other;
    }
}
