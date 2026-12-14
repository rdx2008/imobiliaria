@extends('layouts.auth')

@section('title', 'Crie sua imobiliária')

@section('content')
    <p class="text-center">14 dias grátis, sem cartão.</p>
    <form method="POST" action="{{ route('register.store') }}">
        @csrf
        <div class="form-group mb-3">
            <label class="form-label" for="company">Nome da imobiliária</label>
            <input type="text" class="form-control" id="company" name="company" value="{{ old('company') }}" required maxlength="120" autocomplete="organization">
        </div>
        <div class="form-group mb-3">
            <label class="form-label" for="name">Seu nome</label>
            <input type="text" class="form-control" id="name" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name">
        </div>
        <div class="form-group mb-3">
            <label class="form-label" for="email">E-mail</label>
            <input type="email" class="form-control" id="email" name="email" value="{{ old('email') }}" required maxlength="255" autocomplete="username">
        </div>
        @include('auth.partials.new-password', ['label' => 'Senha'])
        <div class="form-check custom-checkbox mb-4">
            <input type="checkbox" class="form-check-input" id="terms" name="terms" value="1" required>
            <label class="form-check-label" for="terms">Li e aceito os termos de uso e a política de privacidade</label>
        </div>
        <div class="text-center">
            <button type="submit" class="btn btn-primary btn-block">Criar conta</button>
        </div>
    </form>
    <div class="new-account mt-3">
        <p>Já tem conta? <a class="text-primary" href="{{ route('login') }}">Entrar</a></p>
    </div>
@endsection
