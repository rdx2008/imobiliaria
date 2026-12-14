<?php

namespace App\Http\Controllers\App;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\Task;
use App\Models\TenantUser;
use App\Models\Visit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Agenda da semana (visitas e tarefas) e tarefas.
 * Corretor vê só a própria agenda; dono e gestor podem ver a de qualquer membro.
 */
class AgendaController extends Controller
{
    public function __construct(private CurrentTenant $context) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Lead::class);

        $v = $request->validate([
            'semana' => ['nullable', 'date_format:Y-m-d'],
            'membro' => ['nullable', 'uuid'],
        ]);

        $actor = $this->context->membership();
        $isManager = $actor->hasRole(Role::Owner, Role::Manager);

        $userId = $actor->user_id;

        if ($isManager && ! empty($v['membro'])) {
            $userId = TenantUser::where('uuid', $v['membro'])->value('user_id') ?? $userId;
        }

        $start = Carbon::parse($v['semana'] ?? now())->startOfWeek();
        $end = $start->copy()->endOfWeek();

        $visits = Visit::with(['lead.person:id,uuid,name', 'property:id,uuid,code,title,address'])
            ->where('user_id', $userId)->whereBetween('scheduled_at', [$start, $end])
            ->orderBy('scheduled_at')->get();

        $tasks = Task::with(['lead.person:id,uuid,name'])
            ->where('user_id', $userId)->whereBetween('due_at', [$start, $end])
            ->orderBy('due_at')->get();

        $overdue = Task::with(['lead.person:id,uuid,name'])
            ->where('user_id', $userId)->whereNull('done_at')->where('due_at', '<', $start)
            ->orderBy('due_at')->limit(20)->get();

        $days = collect(range(0, 6))->map(fn ($i) => $start->copy()->addDays($i));

        return view('app.agenda.index', [
            'days' => $days,
            'visits' => $visits->groupBy(fn ($v) => $v->scheduled_at->toDateString()),
            'tasks' => $tasks->groupBy(fn ($t) => $t->due_at->toDateString()),
            'overdue' => $overdue,
            'start' => $start,
            'isManager' => $isManager,
            'members' => $isManager ? TenantUser::with('user')->where('is_active', true)->get() : collect(),
            'selectedUserId' => $userId,
        ]);
    }

    public function storeTask(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', Lead::class);

        $v = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::in(array_keys(Task::TYPES))],
            'due_at' => ['required', 'date', 'before:+2 years'],
            'lead' => ['nullable', 'uuid'],
            'assignee' => ['nullable', 'uuid'],
        ]);

        $actor = $this->context->membership();
        $lead = null;

        if (! empty($v['lead'])) {
            $lead = Lead::visibleTo($actor)->where('uuid', $v['lead'])->first()
                ?? throw ValidationException::withMessages(['lead' => 'Lead não encontrado.']);
        }

        // Só a gestão cria tarefa para outra pessoa.
        $userId = $actor->user_id;

        if (! empty($v['assignee']) && $actor->hasRole(Role::Owner, Role::Manager)) {
            $userId = TenantUser::where('uuid', $v['assignee'])->where('is_active', true)->value('user_id')
                ?? throw ValidationException::withMessages(['assignee' => 'Responsável não encontrado.']);
        } elseif ($lead?->assigned_user_id && $actor->hasRole(Role::Owner, Role::Manager)) {
            $userId = $lead->assigned_user_id;
        }

        $task = new Task(['title' => $v['title'], 'type' => $v['type'], 'due_at' => $v['due_at']]);
        $task->lead_id = $lead?->id;
        $task->user_id = $userId;
        $task->created_by_user_id = $actor->user_id;
        $task->save();

        return back()->with('status', 'Tarefa criada.');
    }

    public function completeTask(Task $task): RedirectResponse
    {
        Gate::authorize('update', $task);

        $task->done_at = $task->done_at ? null : now();
        $task->save();

        return back()->with('status', $task->done_at ? 'Tarefa concluída.' : 'Tarefa reaberta.');
    }

    public function destroyTask(Task $task): RedirectResponse
    {
        Gate::authorize('delete', $task);

        $task->delete();

        return back()->with('status', 'Tarefa removida.');
    }
}
