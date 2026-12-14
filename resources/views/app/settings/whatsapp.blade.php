@extends('layouts.app')

@section('title', 'WhatsApp')
@section('subtitle', 'Números conectados e templates de mensagem')

@section('actions')
    <a href="{{ route('app.settings.ai') }}" class="btn btn-light btn-sm">IA de atendimento</a>
@endsection

@section('content')
    @if ($driver !== 'cloud')
        <div class="alert alert-info">Modo de desenvolvimento: as mensagens ficam registradas como enviadas, sem chamar a Meta (<code>WHATSAPP_DRIVER=log</code>).</div>
    @endif
    @unless ($hasSecret)
        <div class="alert alert-warning">O segredo do app da Meta não está configurado (<code>WHATSAPP_APP_SECRET</code>). Sem ele, o sistema recusa todo webhook.</div>
    @endunless

    @if (session('verify_token'))
        <div class="alert alert-success">
            Token de verificação do webhook (mostrado só agora): <code>{{ session('verify_token') }}</code>
        </div>
    @endif

    <div class="row">
        <div class="col-xl-6">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Números</h4></div>
                <div class="card-body">
                    <p class="fs-13">URL do webhook para o painel da Meta:<br><code class="user-select-all">{{ $webhookUrl }}</code></p>

                    @forelse ($numbers as $number)
                        <div class="d-flex justify-content-between align-items-center border-bottom py-2">
                            <div>
                                <div class="font-w600">{{ \App\Support\Phone::format($number->display_phone) }} @if ($number->is_default) <span class="badge light badge-primary">padrão</span> @endif</div>
                                <div class="fs-12 text-muted">ID {{ $number->phone_number_id }} · {{ $number->status === 'active' ? 'ativo' : 'desconectado' }} · token {{ $number->hasToken() ? 'guardado' : 'ausente' }}</div>
                            </div>
                            @if ($isOwner && $number->status === 'active')
                                <form method="POST" action="{{ route('app.settings.whatsapp.numbers.destroy', $number) }}" data-confirm="Desconectar este número? O token será apagado.">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-outline-danger btn-xs" type="submit">Desconectar</button>
                                </form>
                            @endif
                        </div>
                    @empty
                        <p class="text-muted">Nenhum número conectado.</p>
                    @endforelse

                    @if ($isOwner)
                        <h5 class="mt-4">Conectar número</h5>
                        <p class="fs-12 text-muted">Dados do painel do WhatsApp Business da Meta. O token fica criptografado e não aparece mais na tela.</p>
                        <form method="POST" action="{{ route('app.settings.whatsapp.numbers.store') }}" autocomplete="off">
                            @csrf
                            <div class="row">
                                <div class="col-md-6 mb-2"><input class="form-control" name="display_phone" placeholder="Telefone (11) 4000-0000" required maxlength="20" value="{{ old('display_phone') }}" aria-label="Telefone"></div>
                                <div class="col-md-6 mb-2"><input class="form-control" name="phone_number_id" placeholder="Phone number ID" required maxlength="32" value="{{ old('phone_number_id') }}" aria-label="Phone number ID"></div>
                                <div class="col-md-6 mb-2"><input class="form-control" name="waba_id" placeholder="WABA ID (opcional)" maxlength="32" value="{{ old('waba_id') }}" aria-label="WABA ID"></div>
                                <div class="col-md-6 mb-2"><input class="form-control" type="password" name="access_token" placeholder="Token de acesso" required maxlength="1000" aria-label="Token de acesso"></div>
                            </div>
                            @foreach (['display_phone', 'phone_number_id', 'waba_id', 'access_token'] as $field)
                                @error($field) <div class="text-danger fs-13">{{ $message }}</div> @enderror
                            @endforeach
                            <button class="btn btn-primary btn-sm" type="submit">Conectar</button>
                        </form>
                    @else
                        <p class="fs-13 text-muted mt-3 mb-0">Só o dono da imobiliária conecta e desconecta números.</p>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-xl-6">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Templates</h4></div>
                <div class="card-body">
                    <p class="fs-13 text-muted">Fora da janela de 24 h só template aprovado pela Meta pode ser enviado. Use <code>@{{1}}</code>, <code>@{{2}}</code> para as variáveis.</p>

                    <p class="fs-13 text-muted">Para avisar o corretor por WhatsApp quando ele recebe um lead, registre e aprove na Meta um template chamado <code>{{ \App\Actions\AgentAlerts::TEMPLATE }}</code> com três variáveis (nome do corretor, aviso e link). Sem ele, o aviso sai só pelo painel e por e-mail.</p>

                    @forelse ($templates as $template)
                        <div class="border-bottom py-2">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="font-w600">{{ $template->name }}</span>
                                <div class="d-flex gap-1">
                                    <form method="POST" action="{{ route('app.settings.whatsapp.templates.update', $template) }}" class="d-flex gap-1">
                                        @csrf @method('PATCH')
                                        <select name="approval_status" class="form-control form-control-sm" aria-label="Situação">
                                            @foreach (\App\Models\MessageTemplate::STATUSES as $key => $label)
                                                <option value="{{ $key }}" @selected($template->approval_status === $key)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                        <button class="btn btn-light btn-xs" type="submit">Salvar</button>
                                    </form>
                                    <form method="POST" action="{{ route('app.settings.whatsapp.templates.destroy', $template) }}" data-confirm="Remover este template?">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-outline-danger btn-xs" type="submit">Remover</button>
                                    </form>
                                </div>
                            </div>
                            <div class="fs-13 text-muted pre-line">{{ $template->body }}</div>
                        </div>
                    @empty
                        <p class="text-muted">Nenhum template.</p>
                    @endforelse

                    <h5 class="mt-4">Novo template</h5>
                    <form method="POST" action="{{ route('app.settings.whatsapp.templates.store') }}">
                        @csrf
                        <div class="row">
                            <div class="col-md-7 mb-2"><input class="form-control" name="name" placeholder="nome_do_template" required maxlength="64" value="{{ old('name') }}" aria-label="Nome"></div>
                            <div class="col-md-5 mb-2">
                                <select class="form-control" name="category" aria-label="Categoria">
                                    @foreach (\App\Models\MessageTemplate::CATEGORIES as $key => $label)
                                        <option value="{{ $key }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <textarea class="form-control mb-2" name="body" rows="3" maxlength="1024" required placeholder="Olá @{{1}}, ..." aria-label="Texto">{{ old('body') }}</textarea>
                        @foreach (['name', 'category', 'body'] as $field)
                            @error($field) <div class="text-danger fs-13">{{ $message }}</div> @enderror
                        @endforeach
                        <button class="btn btn-primary btn-sm" type="submit">Registrar</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
