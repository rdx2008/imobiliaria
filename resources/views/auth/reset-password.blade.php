@extends('layouts.auth')

@section('title', 'Criar nova senha')

@section('content')
    <form method="POST" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div class="form-group mb-4">
            <label class="form-label" for="email">E-mail</label>
            <input type="email" class="form-control" id="email" name="email" value="{{ old('email', $email) }}" required maxlength="255" autocomplete="username">
        </div>
        @include('auth.partials.new-password')
        <div class="text-center">
            <button type="submit" class="btn btn-primary btn-block">Salvar nova senha</button>
        </div>
    </form>
@endsection
