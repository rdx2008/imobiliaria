@extends('layouts.auth')

@section('title', 'Verificação em duas etapas')

@section('content')
    <p class="text-center">Digite o código de 6 dígitos do seu aplicativo autenticador.</p>
    <form method="POST" action="{{ route('two-factor.verify') }}" autocomplete="off">
        @csrf
        <div class="form-group mb-4">
            <label class="form-label" for="code">Código</label>
            <input type="text" class="form-control text-center fs-18" id="code" name="code" required autofocus
                   inputmode="numeric" autocomplete="one-time-code" maxlength="32" spellcheck="false">
            <small class="form-text text-muted">Sem o celular? Digite um dos seus códigos de recuperação.</small>
        </div>
        <div class="text-center">
            <button type="submit" class="btn btn-primary btn-block">Entrar</button>
        </div>
    </form>
    <div class="new-account mt-3">
        <p><a class="text-primary" href="{{ route('login') }}">Voltar e entrar com outra conta</a></p>
    </div>
@endsection
