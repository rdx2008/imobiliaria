@extends('layouts.app')

@section('title', 'Funil')
@section('subtitle', $isManager ? 'Todos os leads da imobiliária.' : 'Seus leads. Arraste o cartão para mudar de etapa.')

@section('actions')
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('app.leads.index', array_merge($filters, ['view' => $view === 'kanban' ? 'list' : 'kanban'])) }}" class="btn btn-light btn-sm">
            {{ $view === 'kanban' ? 'Ver em lista' : 'Ver em quadro' }}
        </a>
        <a href="{{ route('app.leads.create') }}" class="btn btn-primary btn-sm">+ Novo lead</a>
    </div>
@endsection

@section('content')
    <div class="card">
        <div class="card-body pb-2">
            <form method="GET" action="{{ route('app.leads.index') }}" class="row g-2 align-items-end">
                <input type="hidden" name="view" value="{{ $view }}">
                <div class="col-lg-2 col-6">
                    <label class="form-label" for="f-pipeline">Funil</label>
                    <select id="f-pipeline" name="pipeline" class="form-control">
                        @foreach ($pipelines as $p)
                            <option value="{{ $p->uuid }}" @selected($p->id === $pipeline->id)>{{ $p->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-lg-3 col-6">
                    <label class="form-label" for="f-q">Buscar contato</label>
                    <input type="search" id="f-q" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control" maxlength="80" placeholder="Nome ou telefone">
                </div>
                <div class="col-lg-2 col-6">
                    <label class="form-label" for="f-temp">Temperatura</label>
                    <select id="f-temp" name="temperature" class="form-control">
                        <option value="">Todas</option>
                        @foreach (\App\Models\Lead::TEMPERATURES as $value => $label)
                            <option value="{{ $value }}" @selected(($filters['temperature'] ?? '') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($view === 'list')
                    <div class="col-lg-2 col-6">
                        <label class="form-label" for="f-status">Situação</label>
                        <select id="f-status" name="status" class="form-control">
                            <option value="">Todas</option>
                            @foreach (\App\Enums\LeadStatus::cases() as $status)
                                <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                @if ($isManager)
                    <div class="col-lg-2 col-6">
                        <label class="form-label" for="f-assignee">Responsável</label>
                        <select id="f-assignee" name="assignee" class="form-control">
                            <option value="">Todos</option>
                            @foreach ($members as $member)
                                <option value="{{ $member->uuid }}" @selected(($filters['assignee'] ?? '') === $member->uuid)>{{ $member->user->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="col-lg-1 col-6">
                    <button type="submit" class="btn btn-primary btn-sm w-100">Filtrar</button>
                </div>
            </form>
        </div>
    </div>

    @if ($view === 'kanban')
        <div class="kanban" data-kanban>
            @foreach ($pipeline->stages as $stage)
                @php($cards = $leads->get($stage->id, collect()))
                <div class="kanban-column {{ $stage->is_won ? 'is-won' : '' }} {{ $stage->is_lost ? 'is-lost' : '' }}"
                     data-stage="{{ $stage->uuid }}" data-droppable="{{ $stage->is_lost ? 'false' : 'true' }}">
                    <div class="kanban-column-head">
                        <span class="font-w600 text-black">{{ $stage->name }}</span>
                        <span class="badge badge-sm light badge-primary" data-count>{{ $cards->count() }}</span>
                    </div>
                    <div class="kanban-cards" data-cards>
                        @foreach ($cards as $lead)
                            <a href="{{ route('app.leads.show', $lead) }}" class="kanban-card" draggable="{{ $lead->status->isOpen() ? 'true' : 'false' }}"
                               data-move-url="{{ route('app.leads.stage', $lead) }}">
                                <div class="d-flex justify-content-between align-items-start">
                                    <span class="text-black font-w600">{{ $lead->person->name }}</span>
                                    <span class="temp temp-{{ $lead->temperature }}" title="{{ $lead->temperatureLabel() }}"></span>
                                </div>
                                <div class="fs-12 mt-1">
                                    {{ $lead->property?->code ?? 'Sem imóvel' }} · {{ $lead->source?->name ?? 'Origem não informada' }}
                                </div>
                                <div class="fs-12 mt-1 d-flex justify-content-between">
                                    <span>{{ $lead->stage_changed_at?->diffForHumans(null, true) ?? '' }} na etapa</span>
                                    @if ($isManager)<span>{{ $lead->assignee?->name ?? 'Sem responsável' }}</span>@endif
                                </div>
                                @if ($lead->isOverdueForFirstResponse())
                                    <div class="badge badge-xs badge-danger mt-1">Sem primeiro contato</div>
                                @endif
                            </a>
                        @endforeach
                    </div>
                    @if ($stage->is_lost)
                        <div class="fs-12 text-center mt-2">Use "Marcar como perdido" na ficha do lead.</div>
                    @endif
                </div>
            @endforeach
        </div>
    @else
        <div class="card">
            <div class="card-body">
                @if ($leads->isEmpty())
                    <p class="text-center py-4 mb-0">Nenhum lead encontrado.</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-responsive-md mb-0 align-middle">
                            <thead><tr><th>Contato</th><th>Etapa</th><th>Situação</th><th>Imóvel</th><th>Origem</th>@if ($isManager)<th>Responsável</th>@endif<th>Última atividade</th></tr></thead>
                            <tbody>
                                @foreach ($leads as $lead)
                                    <tr>
                                        <td><a href="{{ route('app.leads.show', $lead) }}" class="text-black font-w600">{{ $lead->person->name }}</a></td>
                                        <td>{{ $lead->stage->name }}</td>
                                        <td><span class="badge light badge-{{ $lead->status->badge() }}">{{ $lead->status->label() }}</span></td>
                                        <td>{{ $lead->property?->code ?? '—' }}</td>
                                        <td>{{ $lead->source?->name ?? '—' }}</td>
                                        @if ($isManager)<td>{{ $lead->assignee?->name ?? '—' }}</td>@endif
                                        <td class="fs-13">{{ $lead->last_activity_at?->diffForHumans() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-3">{{ $leads->links('pagination::bootstrap-5') }}</div>
                @endif
            </div>
        </div>
    @endif
@endsection
