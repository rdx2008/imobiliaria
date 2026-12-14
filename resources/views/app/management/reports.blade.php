@extends('layouts.app')

@section('title', 'Relatórios')
@section('subtitle', 'De '.$from->format('d/m/Y').' a '.$to->format('d/m/Y'))

@section('content')
    <div class="card">
        <div class="card-body pb-2">
            <form method="GET" action="{{ route('app.reports.index') }}" class="row g-2 align-items-end">
                <div class="col-md-3 col-6">
                    <label class="form-label" for="de">De</label>
                    <input type="date" id="de" name="de" value="{{ $period['de'] }}" class="form-control">
                </div>
                <div class="col-md-3 col-6">
                    <label class="form-label" for="ate">Até</label>
                    <input type="date" id="ate" name="ate" value="{{ $period['ate'] }}" class="form-control">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary btn-sm w-100">Aplicar</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header border-0 pb-0">
            <h4 class="card-title">Por corretor</h4>
            <a href="{{ route('app.reports.export', $period + ['tipo' => 'corretores']) }}" class="btn btn-xs btn-light">Exportar CSV</a>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead><tr><th>Corretor</th><th class="text-end">Recebidos</th><th class="text-end">Em aberto</th><th class="text-end">1ª resposta</th><th class="text-end">Prazo estourado</th><th class="text-end">Visitas</th><th class="text-end">Propostas</th><th class="text-end">Ganhos</th><th class="text-end">Perdidos</th></tr></thead>
                    <tbody>
                        @foreach ($members as $row)
                            <tr>
                                <td>{{ $row['member']->user->name }}</td>
                                <td class="text-end">{{ $row['received'] }}</td>
                                <td class="text-end">{{ $row['open'] }}</td>
                                <td class="text-end"><span class="badge light badge-{{ $row['light'] }}">{{ $row['avg_response_min'] === null ? '—' : $row['avg_response_min'].' min' }}</span></td>
                                <td class="text-end">{{ $row['breaches'] }}</td>
                                <td class="text-end">{{ $row['visits'] }}</td>
                                <td class="text-end">{{ $row['proposals'] }}</td>
                                <td class="text-end">{{ $row['won'] }}</td>
                                <td class="text-end">{{ $row['lost'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header border-0 pb-0">
            <h4 class="card-title">Por origem</h4>
            <a href="{{ route('app.reports.export', $period + ['tipo' => 'origens']) }}" class="btn btn-xs btn-light">Exportar CSV</a>
        </div>
        <div class="card-body">
            @if ($sources->isEmpty())
                <p class="mb-0">Nenhum lead no período.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Origem</th><th class="text-end">Leads</th><th class="text-end">Ganhos</th><th class="text-end">Perdidos</th><th class="text-end">Conversão</th></tr></thead>
                        <tbody>
                            @foreach ($sources as $row)
                                <tr>
                                    <td>{{ $row['source'] }}</td>
                                    <td class="text-end">{{ $row['leads'] }}</td>
                                    <td class="text-end">{{ $row['won'] }}</td>
                                    <td class="text-end">{{ $row['lost'] }}</td>
                                    <td class="text-end">{{ number_format($row['conversion'], 1, ',', '.') }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endsection
