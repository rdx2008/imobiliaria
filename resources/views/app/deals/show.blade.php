@extends('layouts.app')

@section('title', 'Negócio '.$deal->property?->code)
@section('subtitle', ($deal->kind === 'rent' ? 'Locação' : 'Venda').' fechada em '.$deal->closed_at->format('d/m/Y').' · '.$deal->lead?->person?->name)

@php($money = \App\Support\Money::class)

@section('actions')
    <a href="{{ route('app.deals.index') }}" class="btn btn-light btn-sm">Negócios</a>
    @if ($deal->lead && ! $deal->lead->trashed() && $isManager)
        <a href="{{ route('app.leads.show', $deal->lead) }}" class="btn btn-light btn-sm">Ver lead</a>
    @endif
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-header border-0 pb-0">
                    <h4 class="card-title">Valores e divisão da comissão</h4>
                    <span class="badge light badge-{{ $deal->statusBadge() }}">{{ $deal->statusLabel() }}</span>
                </div>
                <div class="card-body">
                    @if ($canEdit)
                        @php($rows = old('splits', $deal->splits->map(fn ($s) => ['role' => $s->role, 'member' => $memberByUser[$s->user_id] ?? null, 'label' => $s->label, 'percent' => rtrim(rtrim(number_format((float) $s->percent, 2, ',', ''), '0'), ',')])->all()))
                        @php($rows = array_pad(array_values($rows), max(count($rows) + 2, 4), []))
                        <form method="POST" action="{{ route('app.deals.update', $deal) }}">
                            @csrf @method('PUT')
                            <div class="row">
                                <div class="col-md-5 mb-3">
                                    <label class="form-label" for="amount">Valor do negócio (R$){{ $deal->kind === 'rent' ? ' por mês' : '' }}</label>
                                    <input type="text" class="form-control" id="amount" name="amount" inputmode="decimal" required value="{{ old('amount', $money::input($deal->amount_cents)) }}">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label class="form-label" for="commission_percent">Comissão (% do valor)</label>
                                    <input type="number" class="form-control" id="commission_percent" name="commission_percent" min="0" max="100" step="0.01" value="{{ old('commission_percent', $deal->commission_percent) }}">
                                </div>
                                <div class="col-md-3 mb-3">
                                    <span class="form-label d-block">Comissão hoje</span>
                                    <span class="fs-18 text-black font-w600">{{ $money::format($deal->commission_total_cents) }}</span>
                                </div>
                            </div>

                            <p class="fs-13 text-muted mb-2">Divisão: as partes precisam somar 100% da comissão. Os valores em reais são calculados ao salvar. Deixe em branco as linhas que não usar.</p>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle">
                                    <thead><tr><th>Papel</th><th>Pessoa da equipe</th><th>Nome do parceiro</th><th>% da comissão</th></tr></thead>
                                    <tbody>
                                        @foreach ($rows as $i => $row)
                                            <tr>
                                                <td>
                                                    <select name="splits[{{ $i }}][role]" class="form-control form-control-sm" aria-label="Papel da parte {{ $i + 1 }}">
                                                        <option value="">—</option>
                                                        @foreach (\App\Models\CommissionSplit::ROLES as $key => $label)
                                                            <option value="{{ $key }}" @selected(($row['role'] ?? null) === $key)>{{ $label }}</option>
                                                        @endforeach
                                                    </select>
                                                </td>
                                                <td>
                                                    <select name="splits[{{ $i }}][member]" class="form-control form-control-sm" aria-label="Pessoa da parte {{ $i + 1 }}">
                                                        <option value="">—</option>
                                                        @foreach ($members as $member)
                                                            <option value="{{ $member->uuid }}" @selected(($row['member'] ?? null) === $member->uuid)>{{ $member->user->name }}</option>
                                                        @endforeach
                                                    </select>
                                                </td>
                                                <td><input type="text" name="splits[{{ $i }}][label]" class="form-control form-control-sm" maxlength="80" value="{{ $row['label'] ?? '' }}" aria-label="Parceiro da parte {{ $i + 1 }}"></td>
                                                <td><input type="text" name="splits[{{ $i }}][percent]" class="form-control form-control-sm stage-number" inputmode="decimal" value="{{ $row['percent'] ?? '' }}" aria-label="Percentual da parte {{ $i + 1 }}"></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <button type="submit" class="btn btn-primary">Salvar</button>
                        </form>
                    @else
                        <div class="row mb-3">
                            <div class="col-md-4"><span class="fs-13 d-block">Valor do negócio</span><span class="fs-18 text-black font-w600">{{ $money::format($deal->amount_cents) }}</span></div>
                            <div class="col-md-4"><span class="fs-13 d-block">Comissão</span><span class="fs-18 text-black font-w600">{{ $money::format($deal->commission_total_cents) }}</span> <span class="fs-13">{{ $deal->commission_percent !== null ? '('.rtrim(rtrim(number_format((float) $deal->commission_percent, 2, ',', ''), '0'), ',').'%)' : '' }}</span></div>
                        </div>
                    @endif

                    <h5 class="mt-4">Divisão atual</h5>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Papel</th><th>Quem</th><th class="text-end">%</th><th class="text-end">Valor</th></tr></thead>
                            <tbody>
                                @foreach ($deal->splits as $split)
                                    <tr>
                                        <td>{{ $split->roleLabel() }}</td>
                                        <td>{{ $split->user?->name ?? $split->label ?? ($split->role === 'imobiliaria' ? $currentTenantName : '—') }}</td>
                                        <td class="text-end">{{ rtrim(rtrim(number_format((float) $split->percent, 2, ',', ''), '0'), ',') }}</td>
                                        <td class="text-end text-nowrap">{{ $money::format($split->amount_cents) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-xl-4">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Andamento</h4></div>
                <div class="card-body">
                    <ul class="list-unstyled fs-14 mb-3">
                        <li>Proposta aceita: {{ $deal->closed_at->format('d/m/Y H:i') }}</li>
                        @if ($deal->signed_at)<li>Assinado: {{ $deal->signed_at->format('d/m/Y H:i') }}</li>@endif
                        @if ($deal->paid_at)<li>Comissão paga: {{ $deal->paid_at->format('d/m/Y H:i') }}</li>@endif
                        @if ($deal->cancelled_at)<li class="text-danger">Cancelado: {{ $deal->cancelled_at->format('d/m/Y H:i') }}<br>{{ $deal->cancel_reason }}</li>@endif
                    </ul>

                    @foreach (\App\Models\Deal::ACTIONS as $action => [$from, $to, $label])
                        @continue(! in_array($deal->status, $from, true) || ($action === 'cancel' && ! $isManager))
                        <form method="POST" action="{{ route('app.deals.transition', $deal) }}" class="mb-2" data-confirm="{{ $label }}?{{ $action === 'pay' ? ' Depois disso o negócio não pode mais ser alterado.' : '' }}">
                            @csrf @method('PATCH')
                            <input type="hidden" name="action" value="{{ $action }}">
                            @if ($action === 'cancel')
                                <input type="text" name="reason" class="form-control form-control-sm mb-1" required maxlength="300" placeholder="Motivo do cancelamento" aria-label="Motivo do cancelamento">
                            @endif
                            <button type="submit" class="btn btn-sm w-100 {{ $action === 'cancel' ? 'btn-outline-danger' : 'btn-primary' }}">{{ $label }}</button>
                        </form>
                    @endforeach

                    <p class="fs-13 text-muted mb-0">Assinar muda o imóvel para {{ $deal->kind === 'rent' ? 'alugado' : 'vendido' }}. Cancelar devolve o imóvel para disponível.</p>
                </div>
            </div>
        </div>
    </div>
@endsection
