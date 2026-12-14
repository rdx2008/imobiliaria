@extends('layouts.app')

@section('title', 'Funis e etapas')
@section('subtitle', 'As etapas de ganho e perdido ficam sempre no fim e não podem ser excluídas.')

@section('content')
    @foreach ($pipelines as $pipeline)
        @php($open = $pipeline->stages->reject->isClosing()->values())
        <div class="card">
            <div class="card-header border-0 pb-0 flex-wrap gap-2">
                <form method="POST" action="{{ route('app.pipelines.update', $pipeline) }}" class="d-flex flex-wrap gap-2 align-items-center">
                    @csrf @method('PATCH')
                    <input type="text" class="form-control form-control-sm w-auto" name="name" value="{{ $pipeline->name }}" required maxlength="80" aria-label="Nome do funil">
                    <span class="badge light badge-info">{{ $pipeline->purpose === 'rent' ? 'Locação' : 'Venda' }}</span>
                    @if ($pipeline->is_default)
                        <span class="badge light badge-primary">padrão</span>
                    @else
                        <div class="form-check mb-0">
                            <input type="checkbox" class="form-check-input" id="default-{{ $pipeline->uuid }}" name="is_default" value="1">
                            <label class="form-check-label fs-13" for="default-{{ $pipeline->uuid }}">Tornar padrão</label>
                        </div>
                    @endif
                    <button type="submit" class="btn btn-light btn-xs">Salvar</button>
                </form>
                @unless ($pipeline->is_default)
                    <form method="POST" action="{{ route('app.pipelines.destroy', $pipeline) }}" data-confirm="Excluir o funil {{ $pipeline->name }}?">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-outline-danger btn-xs">Excluir funil</button>
                    </form>
                @endunless
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr><th>Ordem</th><th>Etapa</th><th>Chance de fechar (%)</th><th>Prazo na etapa (horas)</th><th>Leads</th><th></th></tr>
                        </thead>
                        <tbody>
                            @foreach ($pipeline->stages as $stage)
                                @php($formId = 'stage-'.$stage->uuid)
                                @php($total = $counts[$stage->id] ?? 0)
                                <tr>
                                    <td class="text-nowrap">
                                        @if ($stage->isClosing())
                                            <span class="badge light {{ $stage->is_won ? 'badge-success' : 'badge-danger' }}">{{ $stage->is_won ? 'ganho' : 'perdido' }}</span>
                                        @else
                                            @foreach (['up' => '↑', 'down' => '↓'] as $direction => $arrow)
                                                <form method="POST" action="{{ route('app.pipelines.stages.move', [$pipeline, $stage]) }}" class="d-inline">
                                                    @csrf @method('PATCH')
                                                    <input type="hidden" name="direction" value="{{ $direction }}">
                                                    <button type="submit" class="btn btn-light btn-xs" aria-label="{{ $direction === 'up' ? 'Subir' : 'Descer' }} {{ $stage->name }}"
                                                        @disabled(($direction === 'up' && $open->first()->id === $stage->id) || ($direction === 'down' && $open->last()->id === $stage->id))>{{ $arrow }}</button>
                                                </form>
                                            @endforeach
                                        @endif
                                    </td>
                                    <td><input form="{{ $formId }}" type="text" class="form-control form-control-sm" name="name" value="{{ $stage->name }}" required maxlength="60" aria-label="Nome da etapa"></td>
                                    <td>
                                        @if ($stage->isClosing())
                                            {{ $stage->probability }}
                                        @else
                                            <input form="{{ $formId }}" type="number" class="form-control form-control-sm stage-number" name="probability" value="{{ $stage->probability }}" min="0" max="100" required aria-label="Chance de fechar">
                                        @endif
                                    </td>
                                    <td>
                                        @unless ($stage->isClosing())
                                            <input form="{{ $formId }}" type="number" class="form-control form-control-sm stage-number" name="sla_hours" value="{{ $stage->sla_hours }}" min="1" max="720" placeholder="sem prazo" aria-label="Prazo em horas">
                                        @endunless
                                    </td>
                                    <td>{{ $total }}</td>
                                    <td class="text-end text-nowrap">
                                        <form id="{{ $formId }}" method="POST" action="{{ route('app.pipelines.stages.update', [$pipeline, $stage]) }}" class="d-inline">
                                            @csrf @method('PATCH')
                                            <button type="submit" class="btn btn-light btn-xs">Salvar</button>
                                        </form>
                                        @if (! $stage->isClosing() && $open->count() > 1)
                                            <form method="POST" action="{{ route('app.pipelines.stages.destroy', [$pipeline, $stage]) }}" class="d-inline-flex gap-1 align-items-center"
                                                  data-confirm="Excluir a etapa {{ $stage->name }}?{{ $total ? ' Os '.$total.' leads vão para a etapa escolhida.' : '' }}">
                                                @csrf @method('DELETE')
                                                @if ($total)
                                                    <select name="move_to" class="form-control form-control-sm w-auto" required aria-label="Levar os leads para">
                                                        <option value="">Levar leads para…</option>
                                                        @foreach ($open->where('id', '!=', $stage->id) as $other)
                                                            <option value="{{ $other->uuid }}">{{ $other->name }}</option>
                                                        @endforeach
                                                    </select>
                                                @endif
                                                <button type="submit" class="btn btn-outline-danger btn-xs">Excluir</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <form method="POST" action="{{ route('app.pipelines.stages.store', $pipeline) }}" class="d-flex flex-wrap gap-2 align-items-center mt-3">
                    @csrf
                    <input type="text" class="form-control form-control-sm w-auto" name="name" placeholder="Nova etapa" required maxlength="60" aria-label="Nome da nova etapa">
                    <input type="number" class="form-control form-control-sm stage-number" name="probability" placeholder="% fechar" min="0" max="100" required aria-label="Chance de fechar da nova etapa">
                    <input type="number" class="form-control form-control-sm stage-number" name="sla_hours" placeholder="prazo (h)" min="1" max="720" aria-label="Prazo em horas da nova etapa">
                    <button type="submit" class="btn btn-primary btn-xs">Adicionar etapa</button>
                </form>
            </div>
        </div>
    @endforeach

    <div class="card">
        <div class="card-header border-0 pb-0"><h4 class="card-title">Novo funil</h4></div>
        <div class="card-body">
            <p class="fs-13 text-muted">Já vem com as etapas padrão (Novo, Em atendimento, Visita, Proposta, Ganho e Perdido), que você ajusta depois.</p>
            <form method="POST" action="{{ route('app.pipelines.store') }}" class="d-flex flex-wrap gap-2 align-items-center">
                @csrf
                <input type="text" class="form-control w-auto" name="name" placeholder="Nome, como Lançamentos" required maxlength="80" aria-label="Nome do novo funil">
                <select name="purpose" class="form-control w-auto" aria-label="Finalidade">
                    <option value="sale">Venda</option>
                    <option value="rent">Locação</option>
                </select>
                <button type="submit" class="btn btn-primary">Criar funil</button>
            </form>
        </div>
    </div>
@endsection
