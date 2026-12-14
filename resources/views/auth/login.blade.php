@extends('layouts.auth')

@section('title', 'Entrar na sua conta')

@section('content')
    <form method="POST" action="{{ route('login.store') }}" autocomplete="on">
        @csrf
        <div class="form-group mb-4">
            <label class="form-label" for="email">E-mail</label>
            <input type="email" class="form-control" id="email" name="email" value="{{ old('email') }}"
                   required autofocus autocomplete="username" maxlength="255">
        </div>
        <div class="form-group mb-3 mb-sm-4">
            <label class="form-label" for="dz-password">Senha</label>
            <div class="position-relative">
                <input type="password" id="dz-password" name="password" class="form-control"
                       required autocomplete="current-password" maxlength="255">
                <span class="show-pass eye">
                    <i class="fa fa-eye-slash"></i>
                    <i class="fa fa-eye"></i>
                </span>
            </div>
        </div>
        <div class="form-row d-flex flex-wrap justify-content-between align-items-baseline mb-2">
            <div class="form-group mb-sm-4 mb-1">
                <div class="form-check custom-checkbox ms-1">
                    <input type="checkbox" class="form-check-input" id="remember" name="remember" value="1">
                    <label class="form-check-label" for="remember">Manter conectado neste dispositivo</label>
                </div>
            </div>
            <div class="form-group ms-2">
                <a href="{{ route('password.request') }}">Esqueci a senha</a>
            </div>
        </div>
        <div class="text-center">
            <button type="submit" class="btn btn-primary btn-block">Entrar</button>
        </div>
    </form>
    <div class="new-account mt-3">
        <p>Ainda não usa? <a class="text-primary" href="{{ route('register') }}">Crie sua imobiliária grátis</a></p>
    </div>
@endsection
