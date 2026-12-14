@extends('layouts.app')

@section('title', 'Roleta de leads')
@section('subtitle', 'As regras são avaliadas pela prioridade (menor primeiro). Sem regra aplicável, vale o rodízio entre os corretores que recebem leads.')

@php($r = $editing)
@php($c = $r?->conditions ?? [])
@php($s = $r?->schedule ?? [])
@php($days = [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'])

@section('content')
    <div class="row">
        <div class="col-xl-7">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Regras</h4></div>
                <div class="card-body">
                    @forelse ($rules as $rule)
                        <div class="border rounded p-3 mb-3 {{ $rule->is_active ? '' : 'opacity-50' }}">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <span class="badge badge-sm light badge-primary me-1">#{{ $rule->priority }}</span>
                                    <span class="text-black font-w600">{{ $rule->name }}</span>
                                    @unless ($rule->is_active)<span class="badge badge-sm light badge-dark ms-1">pausada</span>@endunless
                                </div>
                                <div class="d-flex gap-1">
                                    <a href="{{ route('app.distribution.index', ['editar' => $rule->uuid]) }}" class="btn btn-xs btn-light">Editar</a>
                                    <form method="POST" action="{{ route('app.distribution.toggle', $rule) }}">
                                        @csrf @method('PATCH')
                                        <button type="submit" class="btn btn-xs btn-light">{{ $rule->is_active ? 'Pausar' : 'Ativar' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('app.distribution.destroy', $rule) }}" data-confirm="Excluir a regra {{ $rule->name }}?">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-xs btn-danger light">Excluir</button>
                                    </form>
                                </div>
                            </div>
                            <div class="fs-13 mt-2">
                                <div><strong>Quando:</strong> {{ $rule->describe() }}{{ $rule->schedule ? ' · '.collect($rule->schedule['days'] ?? [])->map(fn ($d) => $days[$d] ?? $d)->implode(', ').' '.($rule->schedule['start'] ?? '').'–'.($rule->schedule['end'] ?? '') : ' · qualquer horário' }}</div>
                                <div><strong>Como:</strong> {{ \App\Models\LeadDistributionRule::STRATEGIES[$rule->strategy] ?? $rule->strategy }} · 1º contato em até {{ $rule->sla_minutes }} min</div>
                                <div><strong>Entre:</strong>
                                    {{ $rule->target_user_ids ? collect($rule->target_user_ids)->map(fn ($id) => $membersByUser[$id]?->user->name ?? 'membro inativo')->implode(', ') : 'todos os corretores que recebem leads' }}
                                </div>
                            </div>
                        </div>
                    @empty
                        <p>Nenhuma regra. Todos os leads vão pelo rodízio entre os corretores que recebem leads, com 15 minutos para o primeiro contato.</p>
                    @endforelse
                    <p class="fs-13 mb-0">Quem recebe leads e o peso de cada um ficam na tela <a href="{{ route('app.team.index') }}">Equipe</a>.</p>
                </div>
            </div>

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Simulador</h4></div>
                <div class="card-body">
                    <p class="fs-13">Um lead assim cairia para quem? Nada é gravado.</p>
                    <form method="GET" action="{{ route('app.distribution.index') }}" class="row g-2 align-items-end">
                        <input type="hidden" name="simular" value="1">
                        <div class="col-md-3">
                            <label class="form-label" for="sim_pipeline">Funil</label>
                            <select id="sim_pipeline" name="sim_pipeline" class="form-control form-control-sm">
                                @foreach ($pipelines as $p)<option value="{{ $p->uuid }}" @selected(request('sim_pipeline') === $p->uuid)>{{ $p->name }}</option>@endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="sim_source">Origem</label>
                            <select id="sim_source" name="sim_source" class="form-control form-control-sm">
                                <option value="">—</option>
                                @foreach ($sources as $source)<option value="{{ $source->id }}" @selected((string) request('sim_source') === (string) $source->id)>{{ $source->name }}</option>@endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="sim_property">Imóvel</label>
                            <select id="sim_property" name="sim_property" class="form-control form-control-sm">
                                <option value="">—</option>
                                @foreach ($properties as $property)<option value="{{ $property->uuid }}" @selected(request('sim_property') === $property->uuid)>{{ $property->code }}</option>@endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="sim_at">Quando</label>
                            <input type="datetime-local" id="sim_at" name="sim_at" value="{{ request('sim_at') }}" class="form-control form-control-sm">
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-sm btn-primary">Simular</button>
                        </div>
                    </form>
                    @if ($simulation)
                        <div class="alert {{ $simulation['member'] ? 'alert-success' : 'alert-warning' }} mt-3 mb-0">
                            @if ($simulation['member'])
                                Iria para <strong>{{ $simulation['member']->user->name }}</strong>
                                pela regra <strong>{{ $simulation['rule']?->name ?? 'rodízio padrão' }}</strong>,
                                com {{ $simulation['sla_minutes'] }} min para o primeiro contato.
                            @else
                                Ninguém disponível: o lead ficaria sem responsável. Confira quem está recebendo leads na Equipe.
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-xl-5">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">{{ $r ? 'Editar regra' : 'Nova regra' }}</h4></div>
                <div class="card-body">
                    <form method="POST" action="{{ $r ? route('app.distribution.update', $r) : route('app.distribution.store') }}">
                        @csrf
                        @if ($r) @method('PATCH') @endif
                        <div class="row g-2">
                            <div class="col-8">
                                <label class="form-label" for="name">Nome</label>
                                <input type="text" id="name" name="name" class="form-control form-control-sm" required maxlength="80" value="{{ old('name', $r?->name) }}" placeholder="Ex.: Locação Zona Oeste">
                            </div>
                            <div class="col-4">
                                <label class="form-label" for="priority">Prioridade</label>
                                <input type="number" id="priority" name="priority" min="1" max="999" class="form-control form-control-sm" required value="{{ old('priority', $r?->priority ?? 100) }}">
                            </div>

                            <div class="col-12"><hr class="my-2"><span class="font-w600 text-black">Quando aplicar</span></div>
                            <div class="col-12">
                                @foreach (['sale' => 'Venda', 'rent' => 'Locação'] as $value => $label)
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" name="purposes[]" id="p-{{ $value }}" value="{{ $value }}" @checked(in_array($value, old('purposes', $c['purposes'] ?? []), true))>
                                        <label class="form-check-label" for="p-{{ $value }}">{{ $label }}</label>
                                    </div>
                                @endforeach
                            </div>
                            <div class="col-12">
                                <label class="form-label">Origens</label>
                                <div>
                                    @foreach (\App\Models\LeadDistributionRule::SOURCE_KINDS as $value => $label)
                                        <div class="form-check form-check-inline">
                                            <input class="form-check-input" type="checkbox" name="source_kinds[]" id="k-{{ $value }}" value="{{ $value }}" @checked(in_array($value, old('source_kinds', $c['source_kinds'] ?? []), true))>
                                            <label class="form-check-label" for="k-{{ $value }}">{{ $label }}</label>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="types">Tipos de imóvel</label>
                                <select id="types" name="property_type_ids[]" class="form-control form-control-sm" multiple size="4">
                                    @foreach ($types as $type)
                                        <option value="{{ $type->id }}" @selected(in_array($type->id, array_map('intval', old('property_type_ids', $c['property_type_ids'] ?? [])), true))>{{ $type->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="neighborhoods">Bairros (separados por vírgula)</label>
                                <input type="text" id="neighborhoods" name="neighborhoods" class="form-control form-control-sm" maxlength="300" value="{{ old('neighborhoods', implode(', ', $c['neighborhoods'] ?? [])) }}">
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="price_min">Preço a partir de</label>
                                <input type="text" id="price_min" name="price_min" inputmode="decimal" class="form-control form-control-sm" value="{{ old('price_min', \App\Support\Money::input($c['price_min_cents'] ?? null)) }}">
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="price_max">Preço até</label>
                                <input type="text" id="price_max" name="price_max" inputmode="decimal" class="form-control form-control-sm" value="{{ old('price_max', \App\Support\Money::input($c['price_max_cents'] ?? null)) }}">
                            </div>
                            <div class="col-12">
                                <label class="form-label">Dias</label>
                                <div>
                                    @foreach ($days as $value => $label)
                                        <div class="form-check form-check-inline">
                                            <input class="form-check-input" type="checkbox" name="days[]" id="d-{{ $value }}" value="{{ $value }}" @checked(in_array($value, array_map('intval', old('days', $s['days'] ?? [])), true))>
                                            <label class="form-check-label" for="d-{{ $value }}">{{ $label }}</label>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="start">Das</label>
                                <input type="time" id="start" name="start" class="form-control form-control-sm" value="{{ old('start', $s['start'] ?? '') }}">
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="end">Até</label>
                                <input type="time" id="end" name="end" class="form-control form-control-sm" value="{{ old('end', $s['end'] ?? '') }}">
                            </div>

                            <div class="col-12"><hr class="my-2"><span class="font-w600 text-black">Para quem</span></div>
                            <div class="col-12">
                                <label class="form-label" for="strategy">Estratégia</label>
                                <select id="strategy" name="strategy" class="form-control form-control-sm">
                                    @foreach (\App\Models\LeadDistributionRule::STRATEGIES as $value => $label)
                                        <option value="{{ $value }}" @selected(old('strategy', $r?->strategy ?? 'round_robin') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="targets">Entre (vazio = todos os corretores que recebem leads)</label>
                                @php($selectedTargets = old('targets', collect($r?->target_user_ids ?? [])->map(fn ($id) => $membersByUser[$id]?->uuid)->filter()->all()))
                                <select id="targets" name="targets[]" class="form-control form-control-sm" multiple size="5">
                                    @foreach ($members as $member)
                                        <option value="{{ $member->uuid }}" @selected(in_array($member->uuid, $selectedTargets, true))>{{ $member->user->name }} ({{ $member->role->label() }}{{ $member->receives_leads ? '' : ', pausado' }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="sla_minutes">Prazo do 1º contato (min)</label>
                                <input type="number" id="sla_minutes" name="sla_minutes" min="1" max="1440" class="form-control form-control-sm" required value="{{ old('sla_minutes', $r?->sla_minutes ?? 15) }}">
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm w-100 mt-3">{{ $r ? 'Salvar regra' : 'Criar regra' }}</button>
                        @if ($r)
                            <a href="{{ route('app.distribution.index') }}" class="btn btn-light btn-sm w-100 mt-2">Cancelar edição</a>
                        @endif
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
