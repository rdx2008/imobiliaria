@extends('layouts.app')

@section('title', 'Minhas comissões')
@section('subtitle', 'Só as suas partes nos negócios desta imobiliária.')

@php($money = \App\Support\Money::class)

@section('content')
    <div class="row">
        @foreach ([['A receber', $pending], ['Já pago', $paid]] as [$label, $value])
            <div class="col-md-4">
                <div class="card"><div class="card-body py-3"><span class="fs-13">{{ $label }}</span><h3 class="mb-0 text-black">{{ $money::format($value) }}</h3></div></div>
            </div>
        @endforeach
    </div>

    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Fechado em</th><th>Imóvel</th><th>Seu papel</th><th class="text-end">%</th><th class="text-end">Sua parte</th><th>Situação</th></tr></thead>
                    <tbody>
                        @forelse ($splits as $split)
                            <tr>
                                <td>{{ $split->deal->closed_at->format('d/m/Y') }}</td>
                                <td>{{ $split->deal->property?->code }} <span class="fs-12 text-muted">{{ \Illuminate\Support\Str::limit((string) $split->deal->property?->title, 40) }}</span></td>
                                <td>{{ $split->roleLabel() }}</td>
                                <td class="text-end">{{ rtrim(rtrim(number_format((float) $split->percent, 2, ',', ''), '0'), ',') }}</td>
                                <td class="text-end text-nowrap @if ($split->deal->status === 'cancelled') text-decoration-line-through text-muted @endif">{{ $money::format($split->amount_cents) }}</td>
                                <td><span class="badge light badge-{{ $split->deal->statusBadge() }}">{{ $split->deal->statusLabel() }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-muted">Você ainda não tem parte em nenhum negócio.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $splits->links() }}</div>
        </div>
    </div>
@endsection
