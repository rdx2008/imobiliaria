@extends('layouts.app')

@section('title', 'Equipe')
@section('subtitle', 'Convide pessoas e defina o papel de cada uma. Trocar papel ou desativar pede confirmação de senha.')

@php($isOwner = $actor->hasRole(\App\Enums\Role::Owner))

@section('content')
    <div class="row">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-header border-0 pb-0">
                    <h4 class="card-title">Membros</h4>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-responsive-md mb-0">
                            <thead>
                                <tr><th>Nome</th><th>E-mail</th><th>Papel</th><th>Situação</th><th>Roleta</th><th></th></tr>
                            </thead>
                            <tbody>
                                @foreach ($members as $member)
                                    @php($isSelf = $member->user_id === auth()->id())
                                    <tr>
                                        <td>{{ $member->user->name }} @if ($isSelf)<span class="badge badge-sm light badge-info">você</span>@endif</td>
                                        <td>{{ $member->user->email }}</td>
                                        <td>
                                            @if ($isOwner && ! $isSelf)
                                                <form method="POST" action="{{ route('app.team.role', $member) }}">
                                                    @csrf
                                                    @method('PATCH')
                                                    <select name="role" class="form-control form-control-sm"
                                                            data-autosubmit-confirm="Alterar o papel de {{ $member->user->name }} para :role?">
                                                        @foreach (\App\Enums\Role::cases() as $role)
                                                            <option value="{{ $role->value }}" @selected($member->role === $role)>{{ $role->label() }}</option>
                                                        @endforeach
                                                    </select>
                                                </form>
                                            @else
                                                {{ $member->role->label() }}
                                            @endif
                                        </td>
                                        <td>
                                            @if ($member->is_active)
                                                <span class="badge light badge-success">Ativo</span>
                                            @else
                                                <span class="badge light badge-danger">Desativado</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($member->is_active && $member->role !== \App\Enums\Role::Finance)
                                                <form method="POST" action="{{ route('app.team.distribution', $member) }}" class="d-flex gap-1 align-items-center">
                                                    @csrf
                                                    @method('PATCH')
                                                    <select name="receives_leads" class="form-control form-control-sm w-auto" aria-label="Recebe leads de {{ $member->user->name }}">
                                                        <option value="1" @selected($member->receives_leads)>Recebe</option>
                                                        <option value="0" @selected(! $member->receives_leads)>Pausado</option>
                                                    </select>
                                                    <select name="lead_weight" class="form-control form-control-sm w-auto" aria-label="Peso de {{ $member->user->name }}" title="Peso no sorteio">
                                                        @for ($w = 1; $w <= 10; $w++)<option value="{{ $w }}" @selected($member->lead_weight === $w)>×{{ $w }}</option>@endfor
                                                    </select>
                                                    <button type="submit" class="btn btn-xs btn-light">OK</button>
                                                </form>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td class="text-end">
                                            @if (! $isSelf)
                                                @can($member->is_active ? 'deactivate' : 'reactivate', $member)
                                                    <form method="POST" action="{{ route($member->is_active ? 'app.team.deactivate' : 'app.team.reactivate', $member) }}"
                                                          data-confirm="{{ $member->is_active ? 'Desativar '.$member->user->name.'? O acesso será encerrado imediatamente.' : 'Reativar '.$member->user->name.'?' }}">
                                                        @csrf
                                                        @method('PATCH')
                                                        <button type="submit" class="btn btn-xs {{ $member->is_active ? 'btn-danger' : 'btn-success' }} light">
                                                            {{ $member->is_active ? 'Desativar' : 'Reativar' }}
                                                        </button>
                                                    </form>
                                                @endcan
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

        <div class="col-xl-4">
            <div class="card">
                <div class="card-header border-0 pb-0">
                    <h4 class="card-title">Convidar</h4>
                </div>
                <div class="card-body">
                    <form method="POST" action="{{ route('app.team.invite') }}">
                        @csrf
                        <div class="form-group mb-3">
                            <label class="form-label" for="invite-email">E-mail</label>
                            <input type="email" class="form-control" id="invite-email" name="email" value="{{ old('email') }}" required maxlength="255">
                        </div>
                        <div class="form-group mb-3">
                            <label class="form-label" for="invite-role">Papel</label>
                            <select class="form-control" id="invite-role" name="role" required>
                                @foreach ($invitableRoles as $role)
                                    <option value="{{ $role->value }}" @selected(old('role', 'agent') === $role->value)>{{ $role->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary btn-block">Enviar convite</button>
                    </form>
                </div>
            </div>

            @if ($invitations->isNotEmpty())
                <div class="card">
                    <div class="card-header border-0 pb-0">
                        <h4 class="card-title">Convites pendentes</h4>
                    </div>
                    <div class="card-body">
                        @foreach ($invitations as $invitation)
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <div>
                                    <div class="text-black">{{ $invitation->email }}</div>
                                    <small>{{ $invitation->role->label() }} · expira {{ $invitation->expires_at->diffForHumans() }}</small>
                                </div>
                                @if ($isOwner || in_array($invitation->role, \App\Enums\Role::managedByManager(), true))
                                    <form method="POST" action="{{ route('app.team.invitations.destroy', $invitation) }}" data-confirm="Cancelar o convite de {{ $invitation->email }}?">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-xs btn-outline-danger">Cancelar</button>
                                    </form>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    </div>
@endsection
