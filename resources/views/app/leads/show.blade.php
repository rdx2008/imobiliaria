@extends('layouts.app')

@use('App\Support\Money')
@use('App\Support\Phone')

@php($open = $lead->status->isOpen())
@php($q = $lead->qualification ?? [])

@section('title', $lead->person->name)
@section('subtitle', $lead->pipeline->name.' · '.$lead->stage->name.' · '.($lead->source?->name ?? 'origem não informada'))

@section('actions')
    <div class="d-flex flex-wrap gap-2 align-items-start">
        <span class="badge badge-lg light badge-{{ $lead->status->badge() }}">{{ $lead->status->label() }}</span>
        @unless ($open)
            <form method="POST" action="{{ route('app.leads.reopen', $lead) }}" data-confirm="Reabrir este lead?">
                @csrf
                <button type="submit" class="btn btn-sm btn-outline-primary">Reabrir</button>
            </form>
        @endunless
        @if ($isManager)
            <form method="POST" action="{{ route('app.leads.destroy', $lead) }}" data-confirm="Excluir este lead? A linha do tempo deixa de aparecer no funil.">
                @csrf @method('DELETE')
                <button type="submit" class="btn btn-sm btn-outline-danger">Excluir</button>
            </form>
        @endif
    </div>
@endsection

@section('content')
    @if ($lead->isOverdueForFirstResponse())
        <div class="alert alert-danger">Primeiro contato atrasado: o prazo era {{ $lead->first_response_due_at->format('d/m H:i') }}. Registre uma ligação, WhatsApp ou e-mail.</div>
    @endif

    <div class="row">
        <div class="col-xl-4">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Contato</h4></div>
                <div class="card-body">
                    <div class="fs-18 text-black font-w600 mb-1">
                        <a href="{{ route('app.people.show', $lead->person) }}" class="text-black">{{ $lead->person->name }}</a>
                    </div>
                    @if ($lead->person->phone)
                        <div class="mb-1">{{ Phone::format($lead->person->phone) }}</div>
                        <a href="https://wa.me/{{ ltrim($lead->person->phone, '+') }}" target="_blank" rel="noopener noreferrer" class="btn btn-xs btn-success light">Abrir WhatsApp</a>
                        <a href="tel:{{ $lead->person->phone }}" class="btn btn-xs btn-primary light">Ligar</a>
                    @endif
                    @if ($lead->person->email)
                        <div class="mt-2 text-break">{{ $lead->person->email }}</div>
                    @endif
                    <hr>
                    <dl class="row mb-0 fs-14">
                        <dt class="col-5">Responsável</dt><dd class="col-7">{{ $lead->assignee?->name ?? 'Ninguém' }}</dd>
                        <dt class="col-5">Criado</dt><dd class="col-7">{{ $lead->created_at->format('d/m/Y H:i') }}</dd>
                        <dt class="col-5">1º contato</dt><dd class="col-7">{{ $lead->first_responded_at?->format('d/m/Y H:i') ?? 'pendente' }}</dd>
                        @if ($lead->property)
                            <dt class="col-5">Imóvel</dt><dd class="col-7"><a href="{{ route('app.properties.show', $lead->property) }}">{{ $lead->property->code }}</a></dd>
                        @endif
                        @if ($lead->lostReason)
                            <dt class="col-5">Perdido</dt><dd class="col-7">{{ $lead->lostReason->name }}{{ $lead->lost_note ? ' · '.$lead->lost_note : '' }}</dd>
                        @endif
                    </dl>
                    @if ($isManager)
                        <hr>
                        <form method="POST" action="{{ route('app.leads.assign', $lead) }}" class="d-flex gap-2" data-confirm="Transferir este lead?">
                            @csrf
                            <select name="assignee" class="form-control form-control-sm" aria-label="Transferir para">
                                @foreach ($members as $member)
                                    <option value="{{ $member->uuid }}" @selected($member->user_id === $lead->assigned_user_id)>{{ $member->user->name }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-sm btn-light">Transferir</button>
                        </form>
                        @if ($open)
                            <form method="POST" action="{{ route('app.leads.distribute', $lead) }}" class="mt-2" data-confirm="Passar este lead pela roleta? Ele sai do responsável atual.">
                                @csrf
                                <button type="submit" class="btn btn-xs btn-outline-primary w-100">Passar pela roleta</button>
                            </form>
                        @endif
                        @if ($lead->sla_breaches)
                            <div class="fs-12 text-danger mt-2">Prazo estourado {{ $lead->sla_breaches }} vez(es); redistribuído pela roleta.</div>
                        @endif
                    @endif
                </div>
            </div>

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Etapa</h4></div>
                <div class="card-body">
                    @if ($open)
                        <form method="POST" action="{{ route('app.leads.stage', $lead) }}" class="d-flex gap-2 mb-3">
                            @csrf
                            <select name="stage" class="form-control form-control-sm" aria-label="Etapa">
                                @foreach ($lead->pipeline->stages->where('is_lost', false) as $stage)
                                    <option value="{{ $stage->uuid }}" @selected($stage->id === $lead->stage_id)>{{ $stage->name }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-sm btn-primary">Mover</button>
                        </form>
                        <form method="POST" action="{{ route('app.leads.lose', $lead) }}" data-confirm="Marcar este lead como perdido?">
                            @csrf
                            <label class="form-label" for="reason">Marcar como perdido</label>
                            <select id="reason" name="reason" class="form-control form-control-sm mb-2" required>
                                @foreach ($lostReasons as $reason)
                                    <option value="{{ $reason->id }}">{{ $reason->name }}</option>
                                @endforeach
                            </select>
                            <input type="text" name="note" class="form-control form-control-sm mb-2" maxlength="300" placeholder="Detalhe (opcional)">
                            <button type="submit" class="btn btn-sm btn-outline-danger w-100">Perdido</button>
                        </form>
                    @else
                        <p class="mb-0">Lead encerrado em {{ $lead->stage->name }}. Reabra para continuar o atendimento.</p>
                    @endif
                </div>
            </div>

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Qualificação</h4></div>
                <div class="card-body">
                    <form method="POST" action="{{ route('app.leads.update', $lead) }}">
                        @csrf @method('PATCH')
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label" for="q-purpose">Procura</label>
                                <select id="q-purpose" name="qualification[purpose]" class="form-control form-control-sm">
                                    <option value=""></option>
                                    <option value="sale" @selected(($q['purpose'] ?? '') === 'sale')>Comprar</option>
                                    <option value="rent" @selected(($q['purpose'] ?? '') === 'rent')>Alugar</option>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="q-temp">Temperatura</label>
                                <select id="q-temp" name="temperature" class="form-control form-control-sm">
                                    @foreach (\App\Models\Lead::TEMPERATURES as $value => $label)
                                        <option value="{{ $value }}" @selected($lead->temperature === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="q-budget">Até (R$)</label>
                                <input type="text" id="q-budget" name="qualification[budget_max]" class="form-control form-control-sm" value="{{ Money::input($q['budget_max_cents'] ?? null) }}" inputmode="decimal">
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="q-bed">Quartos (mín.)</label>
                                <input type="number" id="q-bed" name="qualification[bedrooms]" min="0" max="20" class="form-control form-control-sm" value="{{ $q['bedrooms'] ?? '' }}">
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="q-regions">Regiões</label>
                                <input type="text" id="q-regions" name="qualification[regions]" maxlength="200" class="form-control form-control-sm" value="{{ $q['regions'] ?? '' }}">
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="q-urgency">Prazo</label>
                                <select id="q-urgency" name="qualification[urgency]" class="form-control form-control-sm">
                                    <option value=""></option>
                                    @foreach (['now' => 'Imediato', '3m' => 'Até 3 meses', '6m' => 'Até 6 meses', 'later' => 'Sem pressa'] as $value => $label)
                                        <option value="{{ $value }}" @selected(($q['urgency'] ?? '') === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label" for="q-property">Imóvel principal</label>
                                <select id="q-property" name="property" class="form-control form-control-sm">
                                    <option value="">Nenhum</option>
                                    @if ($lead->property && ! $properties->contains('id', $lead->property->id))
                                        <option value="{{ $lead->property->uuid }}" selected>{{ $lead->property->code }}</option>
                                    @endif
                                    @foreach ($properties as $property)
                                        <option value="{{ $property->uuid }}" @selected($lead->property_id === $property->id)>{{ $property->code }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <input type="hidden" name="qualification[financing]" value="0">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="q-fin" name="qualification[financing]" value="1" @checked($q['financing'] ?? false)>
                                    <label class="form-check-label" for="q-fin">Vai financiar</label>
                                </div>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary w-100 mt-3">Salvar qualificação</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-xl-8">
            @if ($lead->ai_summary || $lead->conversations->isNotEmpty())
                <div class="card border-info">
                    <div class="card-header border-0 pb-0 d-flex justify-content-between">
                        <h4 class="card-title">{{ $lead->ai_summary ? 'Resumo da IA' : 'WhatsApp' }}</h4>
                        @foreach ($lead->conversations as $conv)
                            <a href="{{ route('app.inbox.show', $conv) }}" class="btn btn-light btn-xs">Abrir conversa @if ($conv->unread_count) ({{ $conv->unread_count }}) @endif</a>
                        @endforeach
                    </div>
                    <div class="card-body">
                        @if ($lead->ai_summary)
                            <p class="mb-0 pre-line">{{ $lead->ai_summary }}</p>
                        @else
                            <p class="mb-0 text-muted">Este lead tem conversa no WhatsApp.</p>
                        @endif
                    </div>
                </div>
            @endif
            @if ($matches->isNotEmpty())
                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Imóveis compatíveis</h4></div>
                    <div class="card-body">
                        <div class="row g-2">
                            @foreach ($matches as $match)
                                <div class="col-md-6">
                                    <a href="{{ route('app.properties.show', $match) }}" class="d-block border rounded p-2 h-100">
                                        <span class="text-primary font-w600">{{ $match->code }}</span> · <span class="text-black">{{ \Illuminate\Support\Str::limit($match->title, 45) }}</span>
                                        <div class="fs-12">{{ $match->type->name }} · {{ $match->bedrooms }} quartos · {{ Money::format($match->sale_price_cents ?? $match->rent_price_cents) }}</div>
                                    </a>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Registrar</h4></div>
                <div class="card-body">
                    <form method="POST" action="{{ route('app.leads.interact', $lead) }}">
                        @csrf
                        <div class="d-flex flex-wrap gap-3 mb-2">
                            @foreach (\App\Enums\LeadEventType::manual() as $type)
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="type" id="t-{{ $type->value }}" value="{{ $type->value }}" @checked($loop->first)>
                                    <label class="form-check-label" for="t-{{ $type->value }}">{{ $type->label() }}</label>
                                </div>
                            @endforeach
                        </div>
                        <textarea name="body" class="form-control mb-2" rows="3" maxlength="2000" required placeholder="O que foi conversado?"></textarea>
                        <button type="submit" class="btn btn-sm btn-primary">Adicionar à linha do tempo</button>
                    </form>
                </div>
            </div>

            <div class="row">
                <div class="col-lg-6">
                    <div class="card">
                        <div class="card-header border-0 pb-0"><h4 class="card-title">Visitas</h4></div>
                        <div class="card-body">
                            @forelse ($lead->visits as $visit)
                                <div class="border-bottom pb-2 mb-2">
                                    <div class="d-flex justify-content-between">
                                        <span class="text-black">{{ $visit->scheduled_at->format('d/m H:i') }} · {{ $visit->property->code }}</span>
                                        <span class="badge light badge-{{ $visit->isOpen() ? 'warning' : ($visit->status === 'done' ? 'success' : 'dark') }}">{{ $visit->statusLabel() }}</span>
                                    </div>
                                    @if ($visit->confirmed_at)
                                        <div class="fs-12 text-success">Confirmada {{ $visit->confirmed_via === 'whatsapp' ? 'pelo contato no WhatsApp' : 'pela equipe' }} em {{ $visit->confirmed_at->format('d/m H:i') }}</div>
                                    @elseif ($visit->confirmation_sent_at)
                                        <div class="fs-12 text-muted">Pedido de confirmação enviado pelo WhatsApp em {{ $visit->confirmation_sent_at->format('d/m H:i') }}</div>
                                    @endif
                                    @if ($visit->status === 'scheduled' && $visit->scheduled_at->isFuture())
                                        <form method="POST" action="{{ route('app.leads.visits.confirmation', [$lead, $visit]) }}" class="mt-1">
                                            @csrf
                                            <button type="submit" class="btn btn-light btn-xs">{{ $visit->confirmation_sent_at ? 'Reenviar pedido de confirmação' : 'Pedir confirmação pelo WhatsApp' }}</button>
                                        </form>
                                    @endif
                                    @if ($visit->feedback)<div class="fs-13 text-pre-line">{{ $visit->feedback }}</div>@endif
                                    @if ($visit->isOpen())
                                        <form method="POST" action="{{ route('app.leads.visits.update', [$lead, $visit]) }}" class="mt-2">
                                            @csrf @method('PATCH')
                                            <div class="d-flex gap-2 mb-1">
                                                <select name="status" class="form-control form-control-sm" aria-label="Situação da visita">
                                                    @foreach (\App\Models\Visit::TRANSITIONS[$visit->status] as $next)
                                                        <option value="{{ $next }}">{{ \App\Models\Visit::STATUSES[$next] }}</option>
                                                    @endforeach
                                                </select>
                                                <select name="feedback_rating" class="form-control form-control-sm" aria-label="Nota">
                                                    <option value="">Nota</option>
                                                    @for ($i = 5; $i >= 1; $i--)<option value="{{ $i }}">{{ $i }}</option>@endfor
                                                </select>
                                            </div>
                                            <input type="text" name="feedback" class="form-control form-control-sm mb-1" maxlength="2000" placeholder="Feedback do cliente">
                                            <button type="submit" class="btn btn-xs btn-primary">Atualizar</button>
                                        </form>
                                    @endif
                                </div>
                            @empty
                                <p>Nenhuma visita.</p>
                            @endforelse

                            @if ($open)
                                <form method="POST" action="{{ route('app.leads.visits.store', $lead) }}" class="mt-2">
                                    @csrf
                                    <label class="form-label">Agendar visita</label>
                                    <select name="property" class="form-control form-control-sm mb-2" required aria-label="Imóvel">
                                        @foreach ($properties as $property)
                                            <option value="{{ $property->uuid }}" @selected($lead->property_id === $property->id)>{{ $property->code }} · {{ \Illuminate\Support\Str::limit($property->title, 30) }}</option>
                                        @endforeach
                                    </select>
                                    <div class="d-flex gap-2 mb-2">
                                        <input type="datetime-local" name="scheduled_at" class="form-control form-control-sm" required aria-label="Data e hora">
                                        <select name="duration_min" class="form-control form-control-sm w-auto" aria-label="Duração">
                                            @foreach ([30, 45, 60, 90, 120] as $min)<option value="{{ $min }}" @selected($min === 60)>{{ $min }} min</option>@endforeach
                                        </select>
                                    </div>
                                    <button type="submit" class="btn btn-sm btn-primary w-100">Agendar</button>
                                </form>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="card">
                        <div class="card-header border-0 pb-0"><h4 class="card-title">Propostas</h4></div>
                        <div class="card-body">
                            @if ($deal)
                                <div class="alert alert-{{ $deal->statusBadge() }} light py-2">
                                    <strong>Negócio fechado:</strong> {{ Money::format($deal->amount_cents) }} · {{ $deal->statusLabel() }}
                                    @if ($myCommission)<br>Sua comissão: <strong>{{ Money::format((int) $myCommission) }}</strong>@endif
                                    @if ($isManager)<br><a href="{{ route('app.deals.show', $deal) }}">Ver valores e divisão da comissão</a>@endif
                                </div>
                            @endif
                            @forelse ($lead->proposals as $proposal)
                                <div class="border-bottom pb-2 mb-2">
                                    <div class="d-flex justify-content-between">
                                        <span class="text-black font-w600">{{ Money::format($proposal->amount_cents) }}{{ $proposal->kind === 'rent' ? '/mês' : '' }}</span>
                                        <span class="badge light badge-{{ $proposal->status === 'accepted' ? 'success' : ($proposal->status === 'rejected' ? 'danger' : 'info') }}">{{ $proposal->statusLabel() }}</span>
                                    </div>
                                    <div class="fs-13">{{ $proposal->property->code }} · por {{ $proposal->createdBy?->name }} em {{ $proposal->created_at->format('d/m') }}{{ $proposal->valid_until ? ' · válida até '.$proposal->valid_until->format('d/m') : '' }}</div>
                                    @if ($proposal->conditions)<div class="fs-13 text-pre-line">{{ $proposal->conditions }}</div>@endif
                                    @if ($open)
                                        <div class="d-flex flex-wrap gap-1 mt-1">
                                            @foreach ($proposal->availableActions() as $action)
                                                <form method="POST" action="{{ route('app.leads.proposals.update', [$lead, $proposal]) }}" data-confirm="{{ \App\Models\Proposal::ACTIONS[$action][2] }}?">
                                                    @csrf @method('PATCH')
                                                    <input type="hidden" name="action" value="{{ $action }}">
                                                    <button type="submit" class="btn btn-xs {{ $action === 'accept' ? 'btn-success' : 'btn-light' }}">{{ \App\Models\Proposal::ACTIONS[$action][2] }}</button>
                                                </form>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @empty
                                <p>Nenhuma proposta.</p>
                            @endforelse

                            @if ($open)
                                <form method="POST" action="{{ route('app.leads.proposals.store', $lead) }}" class="mt-2">
                                    @csrf
                                    <label class="form-label">Nova proposta</label>
                                    <select name="property" class="form-control form-control-sm mb-2" required aria-label="Imóvel">
                                        @foreach ($properties as $property)
                                            <option value="{{ $property->uuid }}" @selected($lead->property_id === $property->id)>{{ $property->code }}</option>
                                        @endforeach
                                    </select>
                                    <div class="d-flex gap-2 mb-2">
                                        <select name="kind" class="form-control form-control-sm w-auto" aria-label="Tipo">
                                            <option value="sale">Compra</option>
                                            <option value="rent">Aluguel</option>
                                        </select>
                                        <input type="text" name="amount" class="form-control form-control-sm" inputmode="decimal" required placeholder="Valor R$" aria-label="Valor">
                                    </div>
                                    @php($countered = $lead->proposals->firstWhere('status', 'countered'))
                                    @if ($countered)
                                        <div class="form-check mb-2">
                                            <input class="form-check-input" type="checkbox" id="parent" name="parent" value="{{ $countered->uuid }}">
                                            <label class="form-check-label" for="parent">Resposta à contraproposta de {{ Money::format($countered->amount_cents) }}</label>
                                        </div>
                                    @endif
                                    <textarea name="conditions" class="form-control form-control-sm mb-2" rows="2" maxlength="3000" placeholder="Condições (entrada, financiamento, prazo)"></textarea>
                                    <input type="date" name="valid_until" class="form-control form-control-sm mb-2" aria-label="Válida até">
                                    <button type="submit" class="btn btn-sm btn-primary w-100">Registrar proposta</button>
                                </form>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Tarefas</h4></div>
                <div class="card-body">
                    @foreach ($lead->tasks as $task)
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="{{ $task->done_at ? 'text-decoration-line-through' : ($task->isOverdue() ? 'text-danger' : 'text-black') }}">
                                {{ $task->due_at->format('d/m H:i') }} · {{ $task->title }} <span class="fs-12">({{ $task->user->name }})</span>
                            </span>
                            <form method="POST" action="{{ route('app.tasks.complete', $task) }}">
                                @csrf @method('PATCH')
                                <button type="submit" class="btn btn-xs btn-light">{{ $task->done_at ? 'Reabrir' : 'Concluir' }}</button>
                            </form>
                        </div>
                    @endforeach
                    <form method="POST" action="{{ route('app.tasks.store') }}" class="d-flex flex-wrap gap-2 mt-2">
                        @csrf
                        <input type="hidden" name="lead" value="{{ $lead->uuid }}">
                        <select name="type" class="form-control form-control-sm w-auto" aria-label="Tipo">
                            @foreach (\App\Models\Task::TYPES as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                        </select>
                        <input type="text" name="title" class="form-control form-control-sm flex-grow-1 w-auto" maxlength="160" required placeholder="Ex.: retornar sobre financiamento" aria-label="Tarefa">
                        <input type="datetime-local" name="due_at" class="form-control form-control-sm w-auto" required aria-label="Prazo">
                        <button type="submit" class="btn btn-sm btn-primary">Criar tarefa</button>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Linha do tempo</h4></div>
                <div class="card-body">
                    <ul class="timeline-list">
                        @foreach ($lead->events as $event)
                            @php($p = $event->payload ?? [])
                            <li>
                                <div class="d-flex justify-content-between">
                                    <span class="text-black font-w600">{{ $event->type->label() }}</span>
                                    <span class="fs-12">{{ $event->created_at->format('d/m/Y H:i') }} · {{ $event->actor?->name ?? 'Sistema' }}</span>
                                </div>
                                @if (! empty($p['body']))<div class="text-pre-line">{{ $p['body'] }}</div>@endif
                                @if (! empty($p['from']) || ! empty($p['to']))<div class="fs-13">{{ $p['from'] ?? '' }}{{ ! empty($p['from']) ? ' → ' : '' }}{{ $p['to'] ?? '' }}</div>@endif
                                @if (! empty($p['reason']))<div class="fs-13">{{ $p['reason'] }}{{ ! empty($p['note']) ? ' · '.$p['note'] : '' }}</div>@endif
                                @if (! empty($p['property']))<div class="fs-13">Imóvel {{ $p['property'] }}{{ ! empty($p['at']) ? ' · '.$p['at'] : '' }}{{ ! empty($p['status']) ? ' · '.$p['status'] : '' }}{{ isset($p['amount_cents']) ? ' · '.Money::format($p['amount_cents']) : '' }}</div>@endif
                                @if (! empty($p['feedback']))<div class="fs-13 text-pre-line">{{ $p['feedback'] }}</div>@endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </div>
    </div>
@endsection
