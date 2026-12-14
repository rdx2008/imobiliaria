@extends('layouts.auth')

@section('title', 'Convite para a equipe')

@section('content')
    <p class="text-center">
        Você foi convidado para a equipe <strong>{{ $invitation->tenant->name }}</strong>
        como <strong>{{ $invitation->role->label() }}</strong>.
    </p>
    <form method="POST" action="{{ route('invitations.accept', $token) }}">
        @csrf
        <div class="form-group mb-3">
            <label class="form-label">E-mail</label>
            <input type="email" class="form-control" value="{{ $invitation->email }}" disabled>
        </div>
        @if ($needsAccount)
            <div class="form-group mb-3">
                <label class="form-label" for="name">Seu nome</label>
                <input type="text" class="form-control" id="name" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name">
            </div>
            @include('auth.partials.new-password', ['label' => 'Crie uma senha'])
        @endif
        <div class="text-center">
            <button type="submit" class="btn btn-primary btn-block">Aceitar convite</button>
        </div>
    </form>
@endsection
