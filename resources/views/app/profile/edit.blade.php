@extends('layouts.app')

@section('title', 'Perfil e segurança')

@section('content')
    <div class="row">
        <div class="col-xl-6">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Dados pessoais</h4></div>
                <div class="card-body">
                    <form method="POST" action="{{ route('app.profile.update') }}">
                        @csrf
                        @method('PATCH')
                        <div class="form-group mb-3">
                            <label class="form-label" for="name">Nome</label>
                            <input type="text" class="form-control" id="name" name="name" value="{{ old('name', $user->name) }}" required maxlength="120">
                        </div>
                        <div class="form-group mb-3">
                            <label class="form-label">E-mail</label>
                            <input type="email" class="form-control" value="{{ $user->email }}" disabled>
                            <small class="form-text text-muted">Para trocar o e-mail, fale com o suporte.</small>
                        </div>
                        <div class="form-group mb-3">
                            <label class="form-label" for="phone">Telefone</label>
                            <input type="tel" class="form-control" id="phone" name="phone" value="{{ old('phone', $user->phone) }}" maxlength="20">
                        </div>
                        <button type="submit" class="btn btn-primary">Salvar</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-xl-6">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Trocar senha</h4></div>
                <div class="card-body">
                    <form method="POST" action="{{ route('app.profile.password') }}">
                        @csrf
                        @method('PUT')
                        <div class="form-group mb-3">
                            <label class="form-label" for="current_password">Senha atual</label>
                            <input type="password" class="form-control" id="current_password" name="current_password" required autocomplete="current-password" maxlength="255">
                        </div>
                        @include('auth.partials.new-password')
                        <p class="fs-13">Ao trocar a senha, todas as outras sessões abertas serão encerradas.</p>
                        <button type="submit" class="btn btn-primary">Trocar senha</button>
                    </form>
                    @if ($user->password_changed_at)
                        <p class="mt-3 mb-0 fs-13">Última troca: {{ $user->password_changed_at->format('d/m/Y H:i') }}</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Avisos de novo lead</h4></div>
                <div class="card-body">
                    <p class="fs-13">O aviso sempre aparece no sino do painel. Escolha por onde mais quer ser avisado.</p>
                    <form method="POST" action="{{ route('app.profile.alerts') }}">
                        @csrf
                        @method('PATCH')
                        <div class="form-check mb-2">
                            <input type="checkbox" class="form-check-input" id="alert_email" name="alert_email" value="1" @checked($user->alert_email)>
                            <label class="form-check-label" for="alert_email">E-mail ({{ $user->email }})</label>
                        </div>
                        <div class="form-check mb-3">
                            <input type="checkbox" class="form-check-input" id="alert_whatsapp" name="alert_whatsapp" value="1" @checked($user->alert_whatsapp)>
                            <label class="form-check-label" for="alert_whatsapp">WhatsApp
                                @if ($user->phone) ({{ \App\Support\Phone::format(\App\Support\Phone::normalize($user->phone)) }}) @else <span class="text-danger">(cadastre seu telefone acima)</span> @endif
                            </label>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">Salvar</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h4 class="card-title mb-1">Verificação em duas etapas
                            @if ($user->hasTwoFactor())
                                <span class="badge light badge-success ms-2">ativa</span>
                            @else
                                <span class="badge light badge-danger ms-2">desativada</span>
                            @endif
                        </h4>
                        <span class="fs-13">Além da senha, um código do aplicativo autenticador a cada login.</span>
                    </div>
                    <a href="{{ route('app.two-factor.show') }}" class="btn btn-primary btn-sm">{{ $user->hasTwoFactor() ? 'Gerenciar' : 'Ativar' }}</a>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Dispositivos conectados</h4></div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Dispositivo</th><th>IP</th><th>Última atividade</th><th></th></tr></thead>
                            <tbody>
                                @foreach ($sessions as $session)
                                    <tr>
                                        <td>{{ \Illuminate\Support\Str::limit($session->user_agent, 80) }}</td>
                                        <td>{{ $session->ip_address }}</td>
                                        <td>{{ \Illuminate\Support\Carbon::createFromTimestamp($session->last_activity)->diffForHumans() }}</td>
                                        <td class="text-end">
                                            @if ($session->id === $currentSessionId)
                                                <span class="badge light badge-success">Esta sessão</span>
                                            @else
                                                <form method="POST" action="{{ route('app.profile.sessions.destroy', $session->id) }}" data-confirm="Encerrar esta sessão?">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-xs btn-outline-danger">Encerrar</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
