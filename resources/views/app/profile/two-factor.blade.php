@extends('layouts.app')

@section('title', 'Verificação em duas etapas')
@section('subtitle', 'Além da senha, um código do seu celular a cada login')

@section('actions')
    <a href="{{ route('app.profile.edit') }}" class="btn btn-light btn-sm">Perfil</a>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-7">
            @if ($newCodes)
                <div class="card border border-warning">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Guarde seus códigos de recuperação</h4></div>
                    <div class="card-body">
                        <p>Eles aparecem <strong>só agora</strong>. Cada um vale uma vez e serve para entrar se você ficar sem o celular. Anote ou guarde num gerenciador de senhas.</p>
                        <div class="row">
                            @foreach ($newCodes as $code)
                                <div class="col-6 mb-2"><code class="fs-16 user-select-all">{{ $code }}</code></div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif

            <div class="card">
                <div class="card-header border-0 pb-0">
                    <h4 class="card-title">Situação
                        @if ($enabled)
                            <span class="badge light badge-success ms-2">ativa</span>
                        @else
                            <span class="badge light badge-danger ms-2">desativada</span>
                        @endif
                    </h4>
                </div>
                <div class="card-body">
                    @if ($pendingSecret)
                        <p><strong>1.</strong> No celular, abra um aplicativo autenticador (Google Authenticator, Microsoft Authenticator, Authy ou 1Password) e leia o código abaixo.</p>
                        <div class="two-factor-qr mb-3">{!! $qr !!}</div>
                        <p class="fs-13">Não consegue ler? Digite esta chave no aplicativo:<br><code class="user-select-all">{{ trim(chunk_split($pendingSecret, 4, ' ')) }}</code></p>

                        <p class="mt-4"><strong>2.</strong> Digite o código de 6 dígitos que o aplicativo mostra.</p>
                        <form method="POST" action="{{ route('app.two-factor.confirm') }}" autocomplete="off" class="d-flex gap-2 align-items-start">
                            @csrf
                            <input type="text" class="form-control w-auto" name="code" required autofocus inputmode="numeric"
                                   autocomplete="one-time-code" maxlength="10" placeholder="000000" aria-label="Código de 6 dígitos">
                            <button type="submit" class="btn btn-primary">{{ $enabled ? 'Trocar de aparelho' : 'Ativar' }}</button>
                        </form>
                        <form method="POST" action="{{ route('app.two-factor.cancel') }}" class="mt-2">
                            @csrf
                            <button type="submit" class="btn btn-link btn-sm ps-0">Cancelar</button>
                        </form>
                    @elseif ($enabled)
                        <p>Ativa desde {{ $user->two_factor_confirmed_at->format('d/m/Y') }}. A cada login pedimos o código do aplicativo.</p>
                        <p class="@if ($recoveryLeft <= 2) text-danger @endif">Códigos de recuperação restantes: <strong>{{ $recoveryLeft }}</strong> de {{ \App\Support\Security\TwoFactor::RECOVERY_CODES }}.</p>

                        <div class="d-flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('app.two-factor.codes') }}" data-confirm="Gerar novos códigos? Os antigos deixam de valer.">
                                @csrf
                                <button type="submit" class="btn btn-light btn-sm">Gerar novos códigos de recuperação</button>
                            </form>
                            <form method="POST" action="{{ route('app.two-factor.start') }}">
                                @csrf
                                <button type="submit" class="btn btn-light btn-sm">Trocar de aparelho</button>
                            </form>
                        </div>

                        @if ($required)
                            <p class="fs-13 text-muted mt-4 mb-0">Seu papel (dono ou gestor) exige a verificação em duas etapas, por isso ela não pode ser desativada.</p>
                        @else
                            <hr>
                            <form method="POST" action="{{ route('app.two-factor.destroy') }}" autocomplete="off" class="d-flex gap-2 align-items-start" data-confirm="Desativar a verificação em duas etapas?">
                                @csrf @method('DELETE')
                                <input type="text" class="form-control w-auto" name="code" required inputmode="numeric" maxlength="10" placeholder="Código atual" aria-label="Código atual do aplicativo">
                                <button type="submit" class="btn btn-outline-danger">Desativar</button>
                            </form>
                        @endif
                    @else
                        @if ($required)
                            <div class="alert alert-warning">Seu papel (dono ou gestor) exige a verificação em duas etapas. O painel fica bloqueado até você ativar.</div>
                        @endif
                        <p>Com ela ativa, quem descobrir sua senha ainda precisa do seu celular para entrar. Você vai precisar de um aplicativo autenticador instalado.</p>
                        <form method="POST" action="{{ route('app.two-factor.start') }}">
                            @csrf
                            <button type="submit" class="btn btn-primary">Ativar agora</button>
                        </form>
                        <p class="fs-13 text-muted mt-2 mb-0">Vamos pedir sua senha antes de começar.</p>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
