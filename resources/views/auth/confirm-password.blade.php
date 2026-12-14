@extends('layouts.auth')

@section('title', 'Confirme sua senha')

@section('content')
    <p class="text-center">Esta é uma ação sensível. Confirme sua senha para continuar. A confirmação vale por 15 minutos.</p>
    <form method="POST" action="{{ route('password.confirm.store') }}">
        @csrf
        <div class="form-group mb-4">
            <label class="form-label" for="password">Senha</label>
            <input type="password" class="form-control" id="password" name="password" required autofocus autocomplete="current-password" maxlength="255">
        </div>
        <div class="text-center">
            <button type="submit" class="btn btn-primary btn-block">Confirmar</button>
        </div>
    </form>
@endsection
