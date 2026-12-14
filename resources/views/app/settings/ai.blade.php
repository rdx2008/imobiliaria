@extends('layouts.app')

@section('title', 'IA de atendimento')
@section('subtitle', 'Atende no WhatsApp, qualifica e passa para o corretor')

@section('actions')
    <a href="{{ route('app.settings.whatsapp') }}" class="btn btn-light btn-sm">Números e templates do WhatsApp</a>
@endsection

@section('content')
    @unless ($hasKey)
        <div class="alert alert-warning">A chave da IA não está configurada no servidor (<code>ANTHROPIC_API_KEY</code>). Enquanto isso, toda conversa vai direto para o corretor.</div>
    @endunless

    <div class="row">
        <div class="col-xl-7">
            <div class="card">
                <div class="card-body">
                    <form method="POST" action="{{ route('app.settings.ai.update') }}">
                        @csrf @method('PATCH')

                        <div class="form-check form-switch mb-3">
                            <input type="hidden" name="enabled" value="0">
                            <input class="form-check-input" type="checkbox" id="enabled" name="enabled" value="1" @checked(old('enabled', $settings->enabled))>
                            <label class="form-check-label" for="enabled">IA atende as conversas novas do WhatsApp</label>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="persona_name">Nome da assistente</label>
                                <input class="form-control" id="persona_name" name="persona_name" maxlength="40" required value="{{ old('persona_name', $settings->persona_name) }}">
                                @error('persona_name') <div class="text-danger fs-13">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="tone">Tom</label>
                                <select class="form-control" id="tone" name="tone">
                                    @foreach (\App\Models\AiSetting::TONES as $key => $label)
                                        <option value="{{ $key }}" @selected(old('tone', $settings->tone) === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="greeting">Saudação da primeira mensagem (opcional)</label>
                            <input class="form-control" id="greeting" name="greeting" maxlength="300" value="{{ old('greeting', $settings->greeting) }}" placeholder="Olá! Sou {{ $settings->persona_name }}, assistente virtual da imobiliária.">
                            <div class="fs-12 text-muted">A IA sempre se apresenta como assistente virtual. Se a saudação não disser isso, o sistema acrescenta.</div>
                        </div>

                        <div class="form-check mb-2">
                            <input type="hidden" name="may_quote_prices" value="0">
                            <input class="form-check-input" type="checkbox" id="may_quote_prices" name="may_quote_prices" value="1" @checked(old('may_quote_prices', $settings->may_quote_prices))>
                            <label class="form-check-label" for="may_quote_prices">Pode informar valores dos imóveis</label>
                        </div>
                        <div class="form-check mb-3">
                            <input type="hidden" name="may_schedule_visits" value="0">
                            <input class="form-check-input" type="checkbox" id="may_schedule_visits" name="may_schedule_visits" value="1" @checked(old('may_schedule_visits', $settings->may_schedule_visits))>
                            <label class="form-check-label" for="may_schedule_visits">Pode registrar pedido de visita (o corretor confirma)</label>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="max_turns">Respostas da IA antes de passar para o corretor</label>
                            <input class="form-control w-auto" type="number" id="max_turns" name="max_turns" min="2" max="40" value="{{ old('max_turns', $settings->max_turns) }}">
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="handoff_keywords">Palavras que chamam um corretor (separe por vírgula)</label>
                            <textarea class="form-control" id="handoff_keywords" name="handoff_keywords" rows="2" maxlength="500">{{ old('handoff_keywords', implode(', ', $settings->handoff_keywords ?? [])) }}</textarea>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="forbidden_topics">Assuntos que a IA não trata (separe por vírgula)</label>
                            <textarea class="form-control" id="forbidden_topics" name="forbidden_topics" rows="2" maxlength="500">{{ old('forbidden_topics', implode(', ', $settings->forbidden_topics ?? [])) }}</textarea>
                            <div class="fs-12 text-muted">Se a resposta da IA tocar num desses assuntos, ela não é enviada e a conversa vai para o corretor.</div>
                        </div>

                        <button type="submit" class="btn btn-primary">Salvar</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-xl-5">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Cota do mês</h4></div>
                <div class="card-body">
                    <p class="fs-28 text-black font-w600 mb-0">{{ $used }} <span class="fs-16 text-muted">de {{ $settings->monthly_quota }} conversas</span></p>
                    <div class="progress mt-2" style="height: 8px">
                        <div class="progress-bar" style="width: {{ min(100, $settings->monthly_quota ? round($used * 100 / $settings->monthly_quota) : 100) }}%"></div>
                    </div>
                    <p class="fs-12 text-muted mt-2 mb-0">Esgotada a cota, as conversas novas vão direto para o corretor.</p>
                </div>
            </div>

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Últimos atendimentos</h4></div>
                <div class="card-body">
                    @forelse ($sessions as $s)
                        <div class="d-flex justify-content-between border-bottom py-2 fs-14">
                            <a href="{{ route('app.inbox.show', $s->conversation) }}">{{ $s->conversation->person->name }}</a>
                            <span class="text-muted">
                                {{ $s->turns }} resp.
                                · {{ $s->status === 'active' ? 'em andamento' : (\App\Models\AiSession::HANDOFF_REASONS[$s->handoff_reason] ?? 'encerrado') }}
                            </span>
                        </div>
                    @empty
                        <p class="text-muted mb-0">Nenhum atendimento ainda.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
@endsection
