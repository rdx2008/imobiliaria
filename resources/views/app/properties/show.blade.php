@extends('layouts.app')

@use('App\Support\Money')

@section('title', $property->code.' · '.$property->title)
@section('subtitle', $property->type->name.' · '.$property->purpose->label().' · '.$property->addressLine())

@section('actions')
    <div class="d-flex flex-wrap gap-2 align-items-start">
        <span class="badge badge-lg light badge-{{ $property->status->badge() }} me-2">{{ $property->status->label() }}</span>
        @foreach ($actions as $action)
            @php($t = \App\Enums\PropertyStatus::transitions()[$action])
            <form method="POST" action="{{ route('app.properties.status', $property) }}" data-confirm="{{ $t['label'] }} o imóvel {{ $property->code }}?">
                @csrf
                <input type="hidden" name="action" value="{{ $action }}">
                <button type="submit" class="btn btn-sm {{ $action === 'publish' ? 'btn-primary' : 'btn-outline-primary' }}">{{ $t['label'] }}</button>
            </form>
        @endforeach
        @if ($canUpdate)
            <a href="{{ route('app.properties.edit', $property) }}" class="btn btn-sm btn-light"><i class="flaticon-381-edit-1 me-1"></i>Editar</a>
        @endif
    </div>
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-header border-0 pb-0">
                    <h4 class="card-title">Fotos <span class="fs-14 text-muted">({{ $property->photos->count() }})</span></h4>
                </div>
                <div class="card-body">
                    @if ($property->photos->isEmpty())
                        <p class="mb-3">Nenhuma foto ainda. Imóveis com fotos recebem muito mais contatos.</p>
                    @else
                        <div class="row g-3 mb-3">
                            @foreach ($property->photos as $photo)
                                <div class="col-md-4 col-6">
                                    <div class="photo-tile {{ $photo->is_cover ? 'is-cover' : '' }}">
                                        @if ($photo->isReady())
                                            <a href="{{ route('app.properties.photos.show', [$property, $photo, 'large']) }}" target="_blank" rel="noopener">
                                                <img src="{{ route('app.properties.photos.show', [$property, $photo, 'thumb']) }}" alt="Foto {{ $loop->iteration }}" loading="lazy">
                                            </a>
                                        @elseif ($photo->status === 'pending')
                                            <div class="photo-placeholder">Processando…</div>
                                        @else
                                            <div class="photo-placeholder text-danger">Arquivo recusado</div>
                                        @endif

                                        @if ($photo->is_cover)
                                            <span class="badge badge-primary photo-cover-badge">Capa</span>
                                        @endif

                                        @if ($canUpdate)
                                            <div class="photo-actions">
                                                @unless ($loop->first)
                                                    <form method="POST" action="{{ route('app.properties.photos.move', [$property, $photo]) }}">
                                                        @csrf @method('PATCH')
                                                        <input type="hidden" name="direction" value="up">
                                                        <button type="submit" class="btn btn-xs btn-light" title="Mover para antes" aria-label="Mover para antes">◀</button>
                                                    </form>
                                                @endunless
                                                @unless ($loop->last)
                                                    <form method="POST" action="{{ route('app.properties.photos.move', [$property, $photo]) }}">
                                                        @csrf @method('PATCH')
                                                        <input type="hidden" name="direction" value="down">
                                                        <button type="submit" class="btn btn-xs btn-light" title="Mover para depois" aria-label="Mover para depois">▶</button>
                                                    </form>
                                                @endunless
                                                @if ($photo->isReady() && ! $photo->is_cover)
                                                    <form method="POST" action="{{ route('app.properties.photos.cover', [$property, $photo]) }}">
                                                        @csrf @method('PATCH')
                                                        <button type="submit" class="btn btn-xs btn-light">Capa</button>
                                                    </form>
                                                @endif
                                                <form method="POST" action="{{ route('app.properties.photos.destroy', [$property, $photo]) }}" data-confirm="Remover esta foto?">
                                                    @csrf @method('DELETE')
                                                    <button type="submit" class="btn btn-xs btn-danger light" aria-label="Remover foto"><i class="flaticon-381-trash-1"></i></button>
                                                </form>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if ($canUpdate)
                        <form method="POST" action="{{ route('app.properties.photos.store', $property) }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-2 align-items-center">
                            @csrf
                            <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required class="form-control form-control-sm w-auto">
                            <button type="submit" class="btn btn-sm btn-primary">Enviar fotos</button>
                            <small class="w-100">Até 20 por envio, 25 MB cada. A localização e os dados do celular são removidos de toda foto.</small>
                        </form>
                    @endif
                </div>
            </div>

            @can('viewOwner', $property)
                <div class="card">
                    <div class="card-header border-0 pb-0">
                        <h4 class="card-title">Documentos <span class="fs-14 text-muted">({{ $property->documents->count() }})</span></h4>
                    </div>
                    <div class="card-body">
                        @forelse ($property->documents as $document)
                            <div class="d-flex flex-wrap justify-content-between align-items-center border-bottom py-2 gap-2">
                                <div>
                                    <span class="badge light badge-info me-1">{{ $document->typeLabel() }}</span>
                                    <span class="text-black font-w600">{{ $document->title }}</span>
                                    <div class="fs-12 text-muted">
                                        {{ strtoupper(\App\Models\PropertyDocument::MIMES[$document->mime] ?? '') }} · {{ number_format($document->size_bytes / 1024, 0, ',', '.') }} KB · enviado por {{ $document->uploadedBy?->name ?? '—' }} em {{ $document->created_at->format('d/m/Y') }}
                                        @if ($document->expires_at)
                                            · <span class="@if ($document->isExpired()) text-danger @endif">{{ $document->isExpired() ? 'venceu' : 'vence' }} em {{ $document->expires_at->format('d/m/Y') }}</span>
                                        @endif
                                    </div>
                                </div>
                                <div class="d-flex gap-1">
                                    <a href="{{ route('app.properties.documents.show', [$property, $document]) }}" class="btn btn-light btn-xs">Baixar</a>
                                    @if ($canUpdate)
                                        <form method="POST" action="{{ route('app.properties.documents.destroy', [$property, $document]) }}" data-confirm="Remover o documento {{ $document->title }}? Não dá para desfazer.">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-outline-danger btn-xs">Remover</button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <p class="mb-3">Nenhum documento.</p>
                        @endforelse

                        @if ($canUpdate)
                            <form method="POST" action="{{ route('app.properties.documents.store', $property) }}" enctype="multipart/form-data" class="row g-2 align-items-end mt-2">
                                @csrf
                                <div class="col-md-3">
                                    <label class="form-label fs-13" for="doc-type">Tipo</label>
                                    <select name="type" id="doc-type" class="form-control form-control-sm" required>
                                        @foreach (\App\Models\PropertyDocument::TYPES as $key => $label)
                                            <option value="{{ $key }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fs-13" for="doc-title">Descrição (opcional)</label>
                                    <input type="text" name="title" id="doc-title" class="form-control form-control-sm" maxlength="120">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label fs-13" for="doc-expires">Vence em (opcional)</label>
                                    <input type="date" name="expires_at" id="doc-expires" class="form-control form-control-sm">
                                </div>
                                <div class="col-md-8">
                                    <input type="file" name="file" accept="application/pdf,image/jpeg,image/png" required class="form-control form-control-sm" aria-label="Arquivo">
                                </div>
                                <div class="col-md-4"><button type="submit" class="btn btn-sm btn-primary">Guardar documento</button></div>
                                <small class="col-12">PDF, JPG ou PNG, até 15 MB. O arquivo é guardado criptografado e cada download fica registrado.</small>
                            </form>
                        @endif
                    </div>
                </div>
            @endcan

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Ficha</h4></div>
                <div class="card-body">
                    <div class="row text-center mb-4">
                        @foreach (['area_useful' => 'm² úteis', 'bedrooms' => 'quartos', 'suites' => 'suítes', 'bathrooms' => 'banheiros', 'parking' => 'vagas'] as $field => $label)
                            <div class="col">
                                <div class="fs-24 text-black font-w600">{{ $property->{$field} === null ? '—' : ($field === 'area_useful' ? number_format((float) $property->{$field}, 0, ',', '.') : $property->{$field}) }}</div>
                                <div class="fs-13">{{ $label }}</div>
                            </div>
                        @endforeach
                    </div>
                    @if ($property->features)
                        <div class="mb-3">
                            @foreach ($property->features as $feature)
                                <span class="badge light badge-primary me-1 mb-1">{{ \App\Models\Property::FEATURES[$feature] ?? $feature }}</span>
                            @endforeach
                        </div>
                    @endif
                    @if ($property->description)
                        <p class="mb-0 text-pre-line">{{ $property->description }}</p>
                    @else
                        <p class="mb-0 text-muted">Sem descrição.</p>
                    @endif
                </div>
            </div>

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Histórico de preço</h4></div>
                <div class="card-body">
                    @if ($property->priceHistory->isEmpty())
                        <p class="mb-0">Sem alterações registradas.</p>
                    @else
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead><tr><th>Quando</th><th>Valor</th><th>De</th><th>Para</th><th>Quem</th><th>Motivo</th></tr></thead>
                                <tbody>
                                    @foreach ($property->priceHistory as $entry)
                                        <tr>
                                            <td class="text-nowrap">{{ $entry->created_at->format('d/m/Y H:i') }}</td>
                                            <td>{{ $entry->field === 'sale' ? 'Venda' : 'Aluguel' }}</td>
                                            <td class="text-nowrap">{{ Money::format($entry->old_cents) }}</td>
                                            <td class="text-nowrap">{{ Money::format($entry->new_cents) }}</td>
                                            <td>{{ $entry->changedBy?->name ?? '—' }}</td>
                                            <td>{{ $entry->reason ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-xl-4">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Valores</h4></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        @if ($property->purpose->forSale())
                            <dt class="col-6">Venda</dt><dd class="col-6 text-end text-black font-w600">{{ Money::format($property->sale_price_cents) }}</dd>
                        @endif
                        @if ($property->purpose->forRent())
                            <dt class="col-6">Aluguel</dt><dd class="col-6 text-end text-black font-w600">{{ Money::format($property->rent_price_cents) }}</dd>
                        @endif
                        <dt class="col-6">Condomínio</dt><dd class="col-6 text-end">{{ Money::format($property->condo_fee_cents) }}</dd>
                        <dt class="col-6">IPTU</dt><dd class="col-6 text-end">{{ Money::format($property->iptu_cents) }}</dd>
                        @can('managePrivileged', \App\Models\Property::class)
                            <dt class="col-6">Comissão</dt><dd class="col-6 text-end">{{ $property->commission_percent !== null ? $property->commission_percent.'%' : '—' }}</dd>
                        @endcan
                    </dl>
                </div>
            </div>

            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Captação</h4></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-5">Captador</dt><dd class="col-7">{{ $property->capturedBy?->name ?? '—' }}</dd>
                        <dt class="col-5">Proprietário</dt>
                        <dd class="col-7">
                            @if (! $canSeeOwner)
                                <span class="text-muted">Visível ao captador e à gestão</span>
                            @elseif ($property->ownerPerson)
                                <a href="{{ route('app.people.show', $property->ownerPerson) }}">{{ $property->ownerPerson->name }}</a>
                            @else
                                —
                            @endif
                        </dd>
                        <dt class="col-5">Exclusividade</dt><dd class="col-7">{{ $property->exclusivity_until?->format('d/m/Y') ?? '—' }}</dd>
                        @if ($canSeeOwner)
                            <dt class="col-5">Chaves</dt><dd class="col-7">{{ $property->keys_location ?? '—' }}</dd>
                        @endif
                        <dt class="col-5">No site</dt><dd class="col-7">{{ $property->published_on_site ? 'Sim' : 'Não' }}{{ $property->highlight ? ' · destaque' : '' }}</dd>
                    </dl>
                </div>
            </div>

            @if ($canDelete)
                <form method="POST" action="{{ route('app.properties.destroy', $property) }}" data-confirm="Excluir o imóvel {{ $property->code }}? Ele sai da carteira, do site e dos portais.">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger btn-block">Excluir imóvel</button>
                </form>
            @endif
        </div>
    </div>
@endsection
