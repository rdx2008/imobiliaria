<div class="agenda-item agenda-task {{ $task->done_at ? 'is-done' : ($task->isOverdue() ? 'is-overdue' : '') }}">
    <div class="d-flex justify-content-between align-items-start gap-1">
        <div>
            <div class="font-w600">{{ $task->due_at->format('d/m H:i') }} · {{ \App\Models\Task::TYPES[$task->type] ?? $task->type }}</div>
            <div class="fs-12">{{ $task->title }}</div>
            @if ($task->lead)
                <a href="{{ route('app.leads.show', $task->lead) }}" class="fs-12">{{ $task->lead->person->name }}</a>
            @endif
        </div>
        <form method="POST" action="{{ route('app.tasks.complete', $task) }}">
            @csrf @method('PATCH')
            <button type="submit" class="btn btn-xs btn-light" title="{{ $task->done_at ? 'Reabrir' : 'Concluir' }}" aria-label="{{ $task->done_at ? 'Reabrir tarefa' : 'Concluir tarefa' }}">{{ $task->done_at ? '↺' : '✓' }}</button>
        </form>
    </div>
</div>
