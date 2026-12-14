<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\SecurityEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Funis e etapas, só para dono e gestor (a rota exige o papel).
 *
 * Regras fixas, para o funil nunca ficar inutilizável:
 * - todo funil tem exatamente uma etapa "ganho" e uma "perdido", sempre no fim;
 * - sempre sobra ao menos uma etapa aberta;
 * - etapa com leads só sai se os leads forem levados para outra etapa do mesmo funil;
 * - funil com leads não é excluído.
 * Etapas são resolvidas dentro do funil da URL (scopeBindings): etapa de outro funil = 404.
 */
class PipelineController extends Controller
{
    public const MAX_PIPELINES = 10;

    public const MAX_STAGES = 15;

    private const STARTER_STAGES = [
        ['Novo', 10, 2, null], ['Em atendimento', 30, 24, null], ['Visita', 50, 72, null], ['Proposta', 75, 72, null],
        ['Ganho', 100, null, 'won'], ['Perdido', 0, null, 'lost'],
    ];

    public function index(): View
    {
        $pipelines = Pipeline::with('stages')->orderByDesc('is_default')->orderBy('id')->get();
        $counts = Lead::withTrashed()->selectRaw('stage_id, count(*) as total')->groupBy('stage_id')->pluck('total', 'stage_id');

        return view('app.settings.pipelines', compact('pipelines', 'counts'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'purpose' => ['required', Rule::in(['sale', 'rent'])],
        ]);

        abort_if(Pipeline::count() >= self::MAX_PIPELINES, 422, 'Limite de funis atingido.');

        DB::transaction(function () use ($data) {
            $pipeline = new Pipeline;
            $pipeline->name = $data['name'];
            $pipeline->purpose = $data['purpose'];
            $pipeline->save();

            foreach (self::STARTER_STAGES as $i => [$name, $probability, $sla, $closing]) {
                $stage = new PipelineStage;
                $stage->pipeline_id = $pipeline->id;
                $stage->name = $name;
                $stage->position = $i + 1;
                $stage->probability = $probability;
                $stage->sla_hours = $sla;
                $stage->is_won = $closing === 'won';
                $stage->is_lost = $closing === 'lost';
                $stage->save();
            }

            SecurityEvent::record('pipeline.created', null, ['pipeline' => $pipeline->uuid]);
        });

        return back()->with('status', 'Funil criado com as etapas padrão.');
    }

    public function update(Request $request, Pipeline $pipeline): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($pipeline, $data, $request) {
            $pipeline->name = $data['name'];

            if ($request->boolean('is_default') && ! $pipeline->is_default) {
                Pipeline::where('is_default', true)->update(['is_default' => false]);
                $pipeline->is_default = true;
            }

            $pipeline->save();
        });

        return back()->with('status', 'Funil atualizado.');
    }

    public function destroy(Pipeline $pipeline): RedirectResponse
    {
        if ($pipeline->is_default || Pipeline::count() <= 1) {
            throw ValidationException::withMessages(['pipeline' => 'O funil padrão não pode ser excluído. Marque outro como padrão antes.']);
        }

        if (Lead::withTrashed()->where('pipeline_id', $pipeline->id)->exists()) {
            throw ValidationException::withMessages(['pipeline' => 'Este funil tem leads (inclusive excluídos, mantidos para auditoria) e não pode ser excluído.']);
        }

        DB::transaction(function () use ($pipeline) {
            SecurityEvent::record('pipeline.deleted', null, ['pipeline' => $pipeline->uuid, 'name' => $pipeline->name]);
            $pipeline->stages()->delete();
            $pipeline->delete();
        });

        return back()->with('status', 'Funil excluído.');
    }

    public function storeStage(Request $request, Pipeline $pipeline): RedirectResponse
    {
        $data = $this->validateStage($request);

        DB::transaction(function () use ($pipeline, $data) {
            $stages = PipelineStage::where('pipeline_id', $pipeline->id)->lockForUpdate()->orderBy('position')->get();
            abort_if($stages->count() >= self::MAX_STAGES, 422, 'Limite de etapas atingido.');

            $stage = new PipelineStage;
            $stage->pipeline_id = $pipeline->id;
            $stage->name = $data['name'];
            $stage->probability = $data['probability'];
            $stage->sla_hours = $data['sla_hours'] ?? null;
            $stage->position = 0;
            $stage->save();

            // Entra depois das etapas abertas e antes de ganho/perdido.
            $open = $stages->reject->isClosing()->values()->push($stage);
            $this->renumber($open->concat($stages->filter->isClosing()->values()));
        });

        return back()->with('status', 'Etapa criada.');
    }

    public function updateStage(Request $request, Pipeline $pipeline, PipelineStage $stage): RedirectResponse
    {
        $data = $this->validateStage($request, closing: $stage->isClosing());

        $stage->name = $data['name'];

        // Ganho é sempre 100% e perdido 0%; nenhuma das duas tem prazo.
        if (! $stage->isClosing()) {
            $stage->probability = $data['probability'];
            $stage->sla_hours = $data['sla_hours'] ?? null;
        }

        $stage->save();

        return back()->with('status', 'Etapa atualizada.');
    }

    public function moveStage(Request $request, Pipeline $pipeline, PipelineStage $stage): RedirectResponse
    {
        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);
        abort_if($stage->isClosing(), 422, 'Ganho e perdido ficam sempre no fim.');

        DB::transaction(function () use ($pipeline, $stage, $data) {
            $stages = PipelineStage::where('pipeline_id', $pipeline->id)->lockForUpdate()->orderBy('position')->get();
            $open = $stages->reject->isClosing()->values();
            $index = $open->search(fn (PipelineStage $s) => $s->id === $stage->id);
            $target = $data['direction'] === 'up' ? $index - 1 : $index + 1;

            if ($index === false || ! $open->has($target)) {
                return;
            }

            $moved = $open->all();
            [$moved[$index], $moved[$target]] = [$moved[$target], $moved[$index]];
            $this->renumber(collect($moved)->concat($stages->filter->isClosing()->values()));
        });

        return back();
    }

    public function destroyStage(Request $request, Pipeline $pipeline, PipelineStage $stage): RedirectResponse
    {
        $data = $request->validate(['move_to' => ['nullable', 'uuid']]);
        abort_if($stage->isClosing(), 422, 'As etapas de ganho e perdido não podem ser excluídas.');

        DB::transaction(function () use ($pipeline, $stage, $data) {
            $stages = PipelineStage::where('pipeline_id', $pipeline->id)->lockForUpdate()->orderBy('position')->get();
            $open = $stages->reject->isClosing();

            if ($open->count() <= 1) {
                throw ValidationException::withMessages(['stage' => 'O funil precisa de ao menos uma etapa aberta.']);
            }

            if (Lead::withTrashed()->where('stage_id', $stage->id)->exists()) {
                // O destino precisa ser outra etapa aberta DESTE funil.
                $target = $open->first(fn (PipelineStage $s) => $s->uuid === ($data['move_to'] ?? null) && $s->id !== $stage->id);

                if (! $target) {
                    throw ValidationException::withMessages(['move_to' => 'Esta etapa tem leads. Escolha para qual etapa eles vão.']);
                }

                Lead::withTrashed()->where('stage_id', $stage->id)->update(['stage_id' => $target->id]);
            }

            SecurityEvent::record('pipeline.stage_deleted', null, ['pipeline' => $pipeline->uuid, 'stage' => $stage->name]);
            $stage->delete();
            $this->renumber($stages->reject(fn (PipelineStage $s) => $s->id === $stage->id)->values());
        });

        return back()->with('status', 'Etapa excluída.');
    }

    /** @return array{name: string, probability?: int, sla_hours?: int|null} */
    private function validateStage(Request $request, bool $closing = false): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'probability' => [$closing ? 'nullable' : 'required', 'integer', 'between:0,100'],
            'sla_hours' => ['nullable', 'integer', 'between:1,720'],
        ]);
    }

    /** @param  \Illuminate\Support\Collection<int, PipelineStage>  $ordered */
    private function renumber($ordered): void
    {
        foreach ($ordered->values() as $i => $stage) {
            if ($stage->position !== $i + 1) {
                $stage->position = $i + 1;
                $stage->save();
            }
        }
    }
}
