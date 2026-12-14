@extends('layouts.app')

@section('title', 'Imóveis')
@section('subtitle', 'Carteira da imobiliária. Só imóveis disponíveis aparecem no site e nos portais.')

@section('actions')
    @can('create', \App\Models\Property::class)
        <a href="{{ route('app.properties.create') }}" class="btn btn-primary rounded light">+ Novo imóvel</a>
    @endcan
@endsection

@section('content')
    <div class="card">
        <div class="card-body pb-2">
            <form method="GET" action="{{ route('app.properties.index') }}" class="row g-2 align-items-end">
                <div class="col-lg-4">
                    <label class="form-label" for="f-q">Buscar</label>
                    <input type="search" id="f-q" name="q" value="{{ $filters['q'] ?? '' }}" class="form-control" placeholder="Código, título, bairro ou cidade" maxlength="80">
                </div>
                <div class="col-lg-2 col-6">
                    <label class="form-label" for="f-status">Situação</label>
                    <select id="f-status" name="status" class="form-control">
                        <option value="">Todas (exceto arquivados)</option>
                        @foreach (\App\Enums\PropertyStatus::cases() as $status)
                            <option value="{{ $status->value }}" @selected(($filters['status'] ?? '') === $status->value)>{{ $status->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-lg-2 col-6">
                    <label class="form-label" for="f-purpose">Finalidade</label>
                    <select id="f-purpose" name="purpose" class="form-control">
                        <option value="">Todas</option>
                        @foreach (\App\Enums\PropertyPurpose::cases() as $purpose)
                            <option value="{{ $purpose->value }}" @selected(($filters['purpose'] ?? '') === $purpose->value)>{{ $purpose->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-lg-2 col-6">
                    <label class="form-label" for="f-type">Tipo</label>
                    <select id="f-type" name="type" class="form-control">
                        <option value="">Todos</option>
                        @foreach ($types as $type)
                            <option value="{{ $type->id }}" @selected((string) ($filters['type'] ?? '') === (string) $type->id)>{{ $type->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-lg-2 col-6">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="f-mine" name="mine" value="1" @checked($filters['mine'] ?? false)>
                        <label class="form-check-label" for="f-mine">Só os que captei</label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm w-100">Filtrar</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            @if ($properties->isEmpty())
                <div class="text-center py-5">
                    <i class="flaticon-381-home-2 fs-35 text-primary"></i>
                    <p class="mt-3 mb-0">Nenhum imóvel encontrado.</p>
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-responsive-md mb-0 align-middle">
                        <thead>
                            <tr><th></th><th>Código</th><th>Imóvel</th><th>Finalidade</th><th class="text-end">Valor</th><th>Situação</th><th>Captador</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($properties as $property)
                                @php($cover = $property->photos->first())
                                <tr>
                                    <td class="property-thumb-cell">
                                        @if ($cover)
                                            <img src="{{ route('app.properties.photos.show', [$property, $cover, 'thumb']) }}" alt="" class="property-thumb" loading="lazy">
                                        @else
                                            <span class="property-thumb property-thumb-empty"><i class="flaticon-381-picture"></i></span>
                                        @endif
                                    </td>
                                    <td><a href="{{ route('app.properties.show', $property) }}" class="text-primary font-w600">{{ $property->code }}</a></td>
                                    <td>
                                        <a href="{{ route('app.properties.show', $property) }}" class="text-black">{{ $property->title }}</a>
                                        <div class="fs-13">{{ $property->type->name }} · {{ $property->addressLine() }}</div>
                                    </td>
                                    <td>{{ $property->purpose->label() }}</td>
                                    <td class="text-end text-nowrap">
                                        @if ($property->sale_price_cents)<div>{{ \App\Support\Money::format($property->sale_price_cents) }}</div>@endif
                                        @if ($property->rent_price_cents)<div class="fs-13">{{ \App\Support\Money::format($property->rent_price_cents) }}/mês</div>@endif
                                    </td>
                                    <td><span class="badge light badge-{{ $property->status->badge() }}">{{ $property->status->label() }}</span></td>
                                    <td class="fs-13">{{ $property->capturedBy?->name ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="mt-3">{{ $properties->links('pagination::bootstrap-5') }}</div>
            @endif
        </div>
    </div>
@endsection
