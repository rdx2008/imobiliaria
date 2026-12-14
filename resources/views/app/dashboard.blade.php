@extends('layouts.app')

@section('title', 'Painel')
@section('subtitle', 'Bem-vindo, '.auth()->user()->name.'. Você está em '.$tenant->name.' como '.$membership->role->label().'.')

@section('content')
    <div class="row">
        <div class="col-xl-3 col-sm-6">
            <div class="card property-card">
                <div class="card-body">
                    <div class="media align-items-center">
                        <div class="media-body me-3">
                            <h2 class="fs-28 text-black font-w600">{{ $stats['members'] }}</h2>
                            <p class="property-p mb-0 text-black font-w500">Membros ativos</p>
                        </div>
                        <i class="flaticon-381-user-7 fs-35 text-primary"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-sm-6">
            <div class="card property-card">
                <div class="card-body">
                    <div class="media align-items-center">
                        <div class="media-body me-3">
                            <h2 class="fs-28 text-black font-w600">{{ $stats['agents'] }}</h2>
                            <p class="property-p mb-0 text-black font-w500">Corretores</p>
                        </div>
                        <i class="flaticon-381-briefcase fs-35 text-success"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-sm-6">
            <div class="card property-card">
                <div class="card-body">
                    <div class="media align-items-center">
                        <div class="media-body me-3">
                            <h2 class="fs-28 text-black font-w600">{{ $stats['pendingInvites'] }}</h2>
                            <p class="property-p mb-0 text-black font-w500">Convites pendentes</p>
                        </div>
                        <i class="flaticon-381-send-2 fs-35 text-warning"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-sm-6">
            <div class="card bg-primary property-bx text-white">
                <div class="card-body">
                    <h4 class="fs-18 text-white">Teste grátis</h4>
                    <span class="fs-35 font-w500">{{ $stats['trialDaysLeft'] ?? '—' }}</span>
                    <span class="fs-14 ms-1">dias restantes</span>
                </div>
            </div>
        </div>
    </div>

    @if ($crm)
        <div class="row">
            <div class="col-xl-6">
                <div class="card">
                    <div class="card-header border-0 pb-0">
                        <h4 class="card-title">Aguardando primeiro contato</h4>
                        <div class="d-flex gap-2">
                            @if ($unreadConversations)
                                <a href="{{ route('app.inbox.index', ['filtro' => 'todas']) }}" class="btn btn-xs btn-danger light">{{ $unreadConversations }} conversa(s) não lida(s)</a>
                            @endif
                            <a href="{{ route('app.leads.create') }}" class="btn btn-xs btn-primary light">+ Lead</a>
                        </div>
                    </div>
                    <div class="card-body">
                        @forelse ($awaiting as $lead)
                            <a href="{{ route('app.leads.show', $lead) }}" class="d-flex justify-content-between align-items-center mb-2">
                                <span class="text-black">{{ $lead->person->name }}@if ($isManager) <span class="fs-12">· {{ $lead->assignee?->name ?? 'sem responsável' }}</span>@endif</span>
                                @if ($lead->isOverdueForFirstResponse())
                                    <span class="badge light badge-danger">atrasado {{ $lead->first_response_due_at->diffForHumans(null, true) }}</span>
                                @elseif ($lead->first_response_due_at)
                                    <span class="badge light badge-warning">prazo {{ $lead->first_response_due_at->format('H:i') }}</span>
                                @else
                                    <span class="badge light badge-danger">sem responsável</span>
                                @endif
                            </a>
                        @empty
                            <p class="mb-0">Nenhum lead esperando. Tudo em dia.</p>
                        @endforelse
                    </div>
                </div>
            </div>
            <div class="col-xl-6">
                <div class="card">
                    <div class="card-header border-0 pb-0">
                        <h4 class="card-title">Visitas de hoje</h4>
                        <a href="{{ route('app.agenda.index') }}" class="fs-14">Agenda{{ $overdueTasks ? ' · '.$overdueTasks.' tarefa(s) atrasada(s)' : '' }}</a>
                    </div>
                    <div class="card-body">
                        @forelse ($todayVisits as $visit)
                            <a href="{{ route('app.leads.show', $visit->lead) }}" class="d-flex justify-content-between mb-2">
                                <span class="text-black">{{ $visit->scheduled_at->format('H:i') }} · {{ $visit->property->code }} · {{ $visit->lead->person->name }}</span>
                                @if ($isManager)<span class="fs-12">{{ $visit->user->name }}</span>@endif
                            </a>
                        @empty
                            <p class="mb-0">Nenhuma visita hoje.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if ($securityEvents->isNotEmpty())
        <div class="row">
            <div class="col-12">
                <div class="card">
                    <div class="card-header border-0 pb-0">
                        <h4 class="card-title">Atividade de segurança recente</h4>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead>
                                    <tr><th>Quando</th><th>Evento</th><th>IP</th></tr>
                                </thead>
                                <tbody>
                                    @foreach ($securityEvents as $event)
                                        <tr>
                                            <td>{{ $event->created_at->format('d/m/Y H:i') }}</td>
                                            <td>{{ __('security.'.$event->event) }}</td>
                                            <td>{{ $event->ip_address }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection
