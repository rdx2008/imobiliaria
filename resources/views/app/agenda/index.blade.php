@extends('layouts.app')

@section('title', 'Agenda')
@section('subtitle', 'Semana de '.$start->format('d/m').' a '.$start->copy()->endOfWeek()->format('d/m'))

@section('actions')
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-light btn-sm" href="{{ route('app.agenda.index', array_filter(['semana' => $start->copy()->subWeek()->toDateString(), 'membro' => request('membro')])) }}">◀ Anterior</a>
        <a class="btn btn-light btn-sm" href="{{ route('app.agenda.index', array_filter(['membro' => request('membro')])) }}">Hoje</a>
        <a class="btn btn-light btn-sm" href="{{ route('app.agenda.index', array_filter(['semana' => $start->copy()->addWeek()->toDateString(), 'membro' => request('membro')])) }}">Próxima ▶</a>
    </div>
@endsection

@section('content')
    @if ($isManager)
        <form method="GET" action="{{ route('app.agenda.index') }}" class="d-flex gap-2 mb-3">
            <input type="hidden" name="semana" value="{{ $start->toDateString() }}">
            <select name="membro" class="form-control form-control-sm w-auto" aria-label="Agenda de">
                @foreach ($members as $member)
                    <option value="{{ $member->uuid }}" @selected($member->user_id === $selectedUserId)>{{ $member->user->name }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-sm btn-primary">Ver agenda</button>
        </form>
    @endif

    @if ($overdue->isNotEmpty())
        <div class="card border-danger">
            <div class="card-header border-0 pb-0"><h4 class="card-title text-danger">Tarefas atrasadas</h4></div>
            <div class="card-body">
                @foreach ($overdue as $task)
                    @include('app.agenda.task', ['task' => $task])
                @endforeach
            </div>
        </div>
    @endif

    <div class="row">
        @foreach ($days as $day)
            @php($key = $day->toDateString())
            <div class="col-xl col-md-4 col-sm-6">
                <div class="card agenda-day {{ $day->isToday() ? 'is-today' : '' }}">
                    <div class="card-header border-0 pb-0">
                        <h4 class="card-title fs-16">{{ ucfirst($day->translatedFormat('D d/m')) }}</h4>
                    </div>
                    <div class="card-body pt-2">
                        @foreach ($visits->get($key, collect()) as $visit)
                            <a href="{{ route('app.leads.show', $visit->lead) }}" class="agenda-item agenda-visit status-{{ $visit->status }}">
                                <div class="font-w600">{{ $visit->scheduled_at->format('H:i') }} · Visita {{ $visit->property->code }}</div>
                                <div class="fs-12">{{ $visit->lead->person->name }} · {{ $visit->statusLabel() }}</div>
                            </a>
                        @endforeach
                        @foreach ($tasks->get($key, collect()) as $task)
                            @include('app.agenda.task', ['task' => $task])
                        @endforeach
                        @if ($visits->get($key, collect())->isEmpty() && $tasks->get($key, collect())->isEmpty())
                            <div class="fs-12 text-muted">Livre</div>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="card">
        <div class="card-header border-0 pb-0"><h4 class="card-title">Nova tarefa</h4></div>
        <div class="card-body">
            <form method="POST" action="{{ route('app.tasks.store') }}" class="d-flex flex-wrap gap-2">
                @csrf
                <select name="type" class="form-control form-control-sm w-auto" aria-label="Tipo">
                    @foreach (\App\Models\Task::TYPES as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </select>
                <input type="text" name="title" class="form-control form-control-sm flex-grow-1 w-auto" maxlength="160" required placeholder="O que fazer" aria-label="Tarefa">
                <input type="datetime-local" name="due_at" class="form-control form-control-sm w-auto" required aria-label="Prazo">
                @if ($isManager)
                    <select name="assignee" class="form-control form-control-sm w-auto" aria-label="Para">
                        @foreach ($members as $member)
                            <option value="{{ $member->uuid }}" @selected($member->user_id === $selectedUserId)>{{ $member->user->name }}</option>
                        @endforeach
                    </select>
                @endif
                <button type="submit" class="btn btn-sm btn-primary">Criar</button>
            </form>
        </div>
    </div>
@endsection
