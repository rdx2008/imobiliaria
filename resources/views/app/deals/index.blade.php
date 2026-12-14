@extends('layouts.app')

@section('title', 'Negócios')
@section('subtitle', 'Um negócio nasce quando uma proposta é aceita no lead.')

@php($money = \App\Support\Money::class)

@section('content')
    <div class="row">
        @foreach ([['Negócios ativos', $totals->deals], ['Valor negociado', $money::format((int) $totals->amount)], ['Comissão total', $money::format((int) $totals->commission)]] as [$label, $value])
            <div class="col-md-4">
                <div class="card"><div class="card-body py-3"><span class="fs-13">{{ $label }}</span><h3 class="mb-0 text-black">{{ $value }}</h3></div></div>
            </div>
        @endforeach
    </div>

    <div class="card">
        <div class="card-header border-0 pb-0 flex-wrap gap-2">
            <h4 class="card-title">Lista</h4>
            <div class="d-flex flex-wrap gap-1">
                <a href="{{ route('app.deals.index') }}" class="btn btn-xs {{ $status ? 'btn-light' : 'btn-primary' }}">Todos</a>
                @foreach (\App\Models\Deal::STATUSES as $key => $label)
                    <a href="{{ route('app.deals.index', ['situacao' => $key]) }}" class="btn btn-xs {{ $status === $key ? 'btn-primary' : 'btn-light' }}">{{ $label }}</a>
                @endforeach
            </div>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Fechado em</th><th>Imóvel</th><th>Cliente</th><th>Corretor</th><th class="text-end">Valor</th><th class="text-end">Comissão</th><th>Situação</th></tr></thead>
                    <tbody>
                        @forelse ($deals as $deal)
                            <tr>
                                <td>{{ $deal->closed_at->format('d/m/Y') }}</td>
                                <td><a class="text-primary font-w600" href="{{ route('app.deals.show', $deal) }}">{{ $deal->property?->code }}</a> <span class="fs-12 text-muted">{{ $deal->kind === 'rent' ? 'locação' : 'venda' }}</span></td>
                                <td>{{ $deal->lead?->person?->name }}</td>
                                <td>{{ $deal->lead?->assignee?->name ?? '—' }}</td>
                                <td class="text-end text-nowrap">{{ $money::format($deal->amount_cents) }}</td>
                                <td class="text-end text-nowrap">{{ $money::format($deal->commission_total_cents) }}</td>
                                <td><span class="badge light badge-{{ $deal->statusBadge() }}">{{ $deal->statusLabel() }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-muted">Nenhum negócio ainda. Aceite uma proposta em um lead para criar o primeiro.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $deals->links() }}</div>
        </div>
    </div>
@endsection
