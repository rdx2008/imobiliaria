@extends('layouts.auth')

@section('title', 'Esqueci a senha')

@section('content')
    <p class="text-center">Informe seu e-mail. Se houver uma conta, enviaremos um link válido por 15 minutos.</p>
    <form method="POST" action="{{ route('password.email') }}">
        @csrf
        <div class="form-group mb-4">
            <label class="form-label" for="email">E-mail</label>
            <input type="email" class="form-control" id="email" name="email" value="{{ old('email') }}" required autofocus maxlength="255" autocomplete="username">
        </div>
        <div class="text-center">
            <button type="submit" class="btn btn-primary btn-block">Enviar link</button>
        </div>
    </form>
    <div class="new-account mt-3 text-center">
        <a class="text-primary" href="{{ route('login') }}">Voltar para entrar</a>
    </div>
@endsection
