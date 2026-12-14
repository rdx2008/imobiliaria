@extends('layouts.app')

@section('title', 'Pessoas')
@section('subtitle', $isAgent
    ? 'Pessoas que você cadastrou e proprietários dos imóveis que você captou.'
    : 'Proprietários, interessados, inquilinos e fiadores da imobiliária.')

@section('actions')
    @if ($canMerge)
        <a href="{{ route('app.people.duplicates') }}" class="btn btn-light rounded">Duplicadas</a>
    @endif
    @can('create', \App\Models\Person::class)
        <a href="{{ route('app.people.create') }}" class="btn btn-primary rounded light">+ Nova pessoa</a>
    @endcan
@endsection

@section('content')
    <div class="card">
        <div class="card-body pb-2">
            <form method="GET" action="{{ route('app.people.index') }}" class="row g-2 align-items-end">
                <div class="col-lg-6">
                    <label class="form-label" for="f-q">Buscar</label>
                    <input type="search" id="f-q" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control" placeholder="Nome, e-mail ou telefone" maxlength="80">
                </div>
                <div class="col-lg-4">
                    <label class="form-label" for="f-kind">Tipo</label>
                    <select id="f-kind" name="kind" class="form-control">
                        <option value="">Todos</option>
                        @foreach (\App\Enums\PersonKind::cases() as $kind)
                            <option value="{{ $kind->value }}" @selected(($filters['kind'] ?? '') === $kind->value)>{{ $kind->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-lg-2">
                    <button type="submit" class="btn btn-primary btn-sm w-100">Filtrar</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            @if ($people->isEmpty())
                <div class="text-center py-5">
                    <i class="flaticon-381-id-card-4 fs-35 text-primary"></i>
                    <p class="mt-3 mb-0">Nenhuma pessoa encontrada.</p>
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-responsive-md mb-0 align-middle">
                        <thead><tr><th>Nome</th><th>Tipo</th><th>Telefone</th><th>E-mail</th><th>Imóveis</th><th>Consentimentos</th></tr></thead>
                        <tbody>
                            @foreach ($people as $person)
                                <tr>
                                    <td><a href="{{ route('app.people.show', $person) }}" class="text-black font-w600">{{ $person->name }}</a></td>
                                    <td>
                                        @foreach ($person->kinds() as $kind)
                                            <span class="badge light badge-primary me-1">{{ $kind->label() }}</span>
                                        @endforeach
                                    </td>
                                    <td class="text-nowrap">{{ \App\Support\Phone::format($person->phone) ?: '—' }}</td>
                                    <td>{{ $person->email ?? '—' }}</td>
                                    <td>{{ $person->owned_properties_count }}</td>
                                    <td>
                                        @forelse ($person->consents as $consent)
                                            <span class="badge light badge-success me-1">{{ $consent->purpose->label() }}</span>
                                        @empty
                                            <span class="badge light badge-warning">Sem consentimento</span>
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-3">{{ $people->links('pagination::bootstrap-5') }}</div>
            @endif
        </div>
    </div>
@endsection
