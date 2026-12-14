@extends('layouts.app')

@section('title', $conversation->person->name)
@section('subtitle', \App\Support\Phone::format($conversation->contact_phone).' · '.$conversation->statusLabel())

@section('actions')
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('app.inbox.index') }}" class="btn btn-light btn-sm">◀ Conversas</a>
        @if ($conversation->lead)
            <a href="{{ route('app.leads.show', $conversation->lead) }}" class="btn btn-light btn-sm">Abrir lead</a>
        @endif
        @if (in_array($conversation->status, ['ai', 'waiting_agent'], true))
            <form method="POST" action="{{ route('app.inbox.take', $conversation) }}">
                @csrf @method('PATCH')
                <button class="btn btn-primary btn-sm" type="submit">Assumir conversa</button>
            </form>
        @endif
        @if ($conversation->status !== 'closed')
            <form method="POST" action="{{ route('app.inbox.close', $conversation) }}" data-confirm="Encerrar esta conversa? Se o contato escrever de novo, ela reabre.">
                @csrf @method('PATCH')
                <button class="btn btn-outline-dark btn-sm" type="submit">Encerrar</button>
            </form>
        @endif
    </div>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-body chat-box">
                    @forelse ($messages as $message)
                        <div class="chat-msg {{ $message->direction === 'in' ? 'is-in' : 'is-out' }} sender-{{ $message->sender_type }}">
                            <div class="chat-bubble">
                                <div class="chat-body">{{ $message->body }}</div>
                                <div class="chat-meta">
                                    {{ $message->senderLabel() }} · {{ ($message->sent_at ?? $message->created_at)->format('d/m H:i') }}
                                    @if ($message->direction === 'out')
                                        · @switch($message->status)
                                            @case('queued') na fila @break
                                            @case('sent') enviada @break
                                            @case('delivered') entregue @break
                                            @case('read') lida @break
                                            @case('failed') <span class="text-danger">não enviada</span> @break
                                        @endswitch
                                    @endif
                                </div>
                            </div>
                        </div>
                    @empty
                        <p class="text-muted mb-0">Sem mensagens.</p>
                    @endforelse
                </div>

                <div class="card-footer">
                    @if ($conversation->status === 'ai')
                        <p class="fs-13 text-muted mb-2">A IA está atendendo. Ao responder, você assume a conversa e a IA para.</p>
                    @endif

                    @if ($conversation->isWindowOpen())
                        <p class="fs-12 text-muted mb-2">Janela de 24 h aberta até {{ $conversation->window_expires_at->format('d/m H:i') }}.</p>
                        <form method="POST" action="{{ route('app.inbox.reply', $conversation) }}">
                            @csrf
                            <div class="d-flex gap-2">
                                <textarea name="body" class="form-control" rows="2" maxlength="4000" required aria-label="Mensagem" placeholder="Escreva a mensagem">{{ old('body') }}</textarea>
                                <button class="btn btn-primary" type="submit">Enviar</button>
                            </div>
                            @error('body') <div class="text-danger fs-13 mt-1">{{ $message }}</div> @enderror
                        </form>
                    @else
                        <p class="fs-13 text-warning mb-2">A janela de 24 h fechou. Pela regra da Meta, só dá para mandar template aprovado até o contato responder.</p>
                        @if ($templates->isEmpty())
                            <p class="fs-13 text-muted mb-0">Nenhum template aprovado. Cadastre em IA e WhatsApp.</p>
                        @else
                            <form method="POST" action="{{ route('app.inbox.template', $conversation) }}" class="row g-2">
                                @csrf
                                <div class="col-md-5">
                                    <select name="template" class="form-control" required aria-label="Template">
                                        @foreach ($templates as $template)
                                            <option value="{{ $template->uuid }}">{{ $template->name }} ({{ $template->variables }} var.)</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-3"><input name="values[]" class="form-control" maxlength="200" placeholder="Variável 1"></div>
                                <div class="col-md-2"><input name="values[]" class="form-control" maxlength="200" placeholder="Variável 2"></div>
                                <div class="col-md-2"><button class="btn btn-primary w-100" type="submit">Enviar</button></div>
                                @error('template') <div class="text-danger fs-13">{{ $message }}</div> @enderror
                                @error('values') <div class="text-danger fs-13">{{ $message }}</div> @enderror
                            </form>
                        @endif
                    @endif
                </div>
            </div>
        </div>

        <div class="col-xl-4">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Atendimento</h4></div>
                <div class="card-body">
                    <dl class="mb-0 fs-14">
                        <dt>Responsável</dt>
                        <dd>{{ $conversation->assignee?->name ?? $conversation->lead?->assignee?->name ?? 'Sem responsável' }}</dd>
                        <dt>Número da imobiliária</dt>
                        <dd>{{ \App\Support\Phone::format($conversation->number->display_phone) }}</dd>
                        @if ($conversation->lead)
                            <dt>Lead</dt>
                            <dd>{{ $conversation->lead->status->label() }} · {{ $conversation->lead->stage?->name }}</dd>
                        @endif
                    </dl>
                </div>
            </div>

            @if ($session)
                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">IA</h4></div>
                    <div class="card-body fs-14">
                        <p class="mb-2">
                            {{ $session->status === 'active' ? 'Atendendo agora' : 'Encerrou' }}
                            · {{ $session->turns }} {{ $session->turns === 1 ? 'resposta' : 'respostas' }}
                            @if ($session->handoff_reason)
                                <br><span class="text-muted">{{ \App\Models\AiSession::HANDOFF_REASONS[$session->handoff_reason] ?? $session->handoff_reason }}</span>
                            @endif
                        </p>
                        @if ($session->suspicious)
                            <p class="text-warning mb-2">O contato tentou mudar as regras da IA. Ela continuou normalmente.</p>
                        @endif
                        @if ($session->summary)
                            <h6 class="mt-3">Resumo</h6>
                            <p class="mb-0 pre-line">{{ $session->summary }}</p>
                        @endif
                        @if (! empty($session->shown_codes))
                            <h6 class="mt-3">Imóveis mostrados</h6>
                            <p class="mb-0">{{ implode(', ', $session->shown_codes) }}</p>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>
@endsection
