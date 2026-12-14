<div class="fs-12 mb-2">Atualizado às {{ $updatedAt->format('H:i:s') }}</div>

<div class="row">
    <div class="col-xl-4">
        <div class="card">
            <div class="card-header border-0 pb-0"><h4 class="card-title">Leads hoje</h4><span class="fs-24 text-black font-w600">{{ $leadsToday->sum() }}</span></div>
            <div class="card-body">
                @forelse ($leadsToday as $source => $total)
                    <div class="d-flex justify-content-between mb-1"><span>{{ $source }}</span><span class="text-black font-w600">{{ $total }}</span></div>
                @empty
                    <p class="mb-0">Nenhum lead hoje ainda.</p>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="card {{ $breaching->isNotEmpty() ? 'border-danger' : '' }}">
            <div class="card-header border-0 pb-0"><h4 class="card-title">Estourando o prazo agora</h4><span class="fs-24 font-w600 {{ $breaching->isNotEmpty() ? 'text-danger' : 'text-black' }}">{{ $breaching->count() }}</span></div>
            <div class="card-body">
                @forelse ($breaching as $lead)
                    <a href="{{ route('app.leads.show', $lead) }}" class="d-flex justify-content-between mb-1">
                        <span class="text-black">{{ $lead->person->name }}</span>
                        <span class="fs-12">{{ $lead->assignee?->name }} · {{ $lead->first_response_due_at->diffForHumans(null, true) }}</span>
                    </a>
                @empty
                    <p class="mb-0">Ninguém atrasado. A roleta redistribui automaticamente quem passar do prazo.</p>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-xl-4">
        <div class="card">
            <div class="card-header border-0 pb-0"><h4 class="card-title">Sem responsável</h4><span class="fs-24 text-black font-w600">{{ $unassigned->count() }}</span></div>
            <div class="card-body">
                @forelse ($unassigned as $lead)
                    <a href="{{ route('app.leads.show', $lead) }}" class="d-block mb-1 text-black">{{ $lead->person->name }}</a>
                @empty
                    <p class="mb-0">Todos os leads têm responsável.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header border-0 pb-0"><h4 class="card-title">Equipe nos últimos 30 dias</h4></div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead><tr><th>Corretor</th><th class="text-end">Recebidos</th><th class="text-end">Em aberto</th><th class="text-end">1ª resposta</th><th class="text-end">Prazo estourado</th><th class="text-end">Visitas</th><th class="text-end">Ganhos</th></tr></thead>
                <tbody>
                    @foreach ($members as $row)
                        <tr>
                            <td>{{ $row['member']->user->name }}{{ $row['member']->receives_leads ? '' : ' (pausado)' }}</td>
                            <td class="text-end">{{ $row['received'] }}</td>
                            <td class="text-end">{{ $row['open'] }}</td>
                            <td class="text-end"><span class="badge light badge-{{ $row['light'] }}">{{ $row['avg_response_min'] === null ? '—' : $row['avg_response_min'].' min' }}</span></td>
                            <td class="text-end">{{ $row['breaches'] }}</td>
                            <td class="text-end">{{ $row['visits'] }}</td>
                            <td class="text-end">{{ $row['won'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="fs-12 mb-0 mt-2">Semáforo da 1ª resposta: verde até 15 min, amarelo até 1 h, vermelho acima.</p>
    </div>
</div>

<div class="row">
    @foreach ($pipelines as $pipeline)
        <div class="col-xl-6">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Funil de {{ mb_strtolower($pipeline->name) }} (em aberto)</h4></div>
                <div class="card-body">
                    @php($max = max(1, $pipeline->stages->map(fn ($s) => (int) ($stageCounts[$s->id] ?? 0))->max()))
                    @foreach ($pipeline->stages->where('is_won', false)->where('is_lost', false) as $stage)
                        @php($n = (int) ($stageCounts[$stage->id] ?? 0))
                        <div class="d-flex align-items-center mb-2">
                            <span class="funnel-label">{{ $stage->name }}</span>
                            <div class="progress flex-grow-1 mx-2" style="height: 10px"><div class="progress-bar bg-primary" style="width: {{ round($n / $max * 100) }}%"></div></div>
                            <span class="text-black font-w600">{{ $n }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endforeach
</div>

@if ($staleProperties->isNotEmpty())
    <div class="card">
        <div class="card-header border-0 pb-0"><h4 class="card-title">Imóveis disponíveis sem visita há 30 dias</h4></div>
        <div class="card-body">
            @foreach ($staleProperties as $property)
                <a href="{{ route('app.properties.show', $property) }}" class="badge light badge-warning me-1 mb-1">{{ $property->code }} · {{ \Illuminate\Support\Str::limit($property->title, 30) }}</a>
            @endforeach
        </div>
    </div>
@endif
