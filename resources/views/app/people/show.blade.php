@extends('layouts.app')

@section('title', $person->name)
@section('subtitle', collect($person->kinds())->map->label()->implode(' · ') ?: 'Pessoa')

@section('actions')
    @if ($canUpdate)
        <a href="{{ route('app.people.edit', $person) }}" class="btn btn-sm btn-light"><i class="flaticon-381-edit-1 me-1"></i>Editar</a>
    @endif
@endsection

@section('content')
    <div class="row">
        <div class="col-xl-5">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Dados</h4></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-5">Telefone</dt><dd class="col-7">{{ \App\Support\Phone::format($person->phone) ?: '—' }}</dd>
                        <dt class="col-5">E-mail</dt><dd class="col-7 text-break">{{ $person->email ?? '—' }}</dd>
                        <dt class="col-5">Documento</dt><dd class="col-7">{{ $person->maskedDocument() ?? '—' }}</dd>
                        <dt class="col-5">Nascimento</dt><dd class="col-7">{{ $person->birth_date?->format('d/m/Y') ?? '—' }}</dd>
                        <dt class="col-5">Origem</dt><dd class="col-7">{{ $person->source ?? '—' }}</dd>
                        <dt class="col-5">Cadastrado por</dt><dd class="col-7">{{ $person->createdBy?->name ?? '—' }} em {{ $person->created_at->format('d/m/Y') }}</dd>
                    </dl>
                    @if ($person->notes)
                        <hr>
                        <p class="mb-0 text-pre-line">{{ $person->notes }}</p>
                    @endif
                </div>
            </div>

            @if ($person->ownedProperties->isNotEmpty())
                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Imóveis como proprietário</h4></div>
                    <div class="card-body">
                        @foreach ($person->ownedProperties as $property)
                            <div class="d-flex justify-content-between mb-2">
                                <a href="{{ route('app.properties.show', $property) }}">{{ $property->code }} · {{ $property->title }}</a>
                                <span class="badge light badge-{{ $property->status->badge() }}">{{ $property->status->label() }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($canDelete)
                <form method="POST" action="{{ route('app.people.destroy', $person) }}" data-confirm="Excluir {{ $person->name }}? Os consentimentos registrados são mantidos como prova.">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger btn-block">Excluir pessoa</button>
                </form>
            @endif
        </div>

        <div class="col-xl-7">
            <div class="card">
                <div class="card-header border-0 pb-0"><h4 class="card-title">Consentimentos (LGPD)</h4></div>
                <div class="card-body">
                    @if ($person->consents->isEmpty())
                        <p>Nenhum consentimento registrado. Sem consentimento de contato, a pessoa não deve receber mensagens ativas.</p>
                    @else
                        <div class="table-responsive mb-3">
                            <table class="table table-sm mb-0 align-middle">
                                <thead><tr><th>Finalidade</th><th>Canal</th><th>Registrado</th><th>Situação</th><th></th></tr></thead>
                                <tbody>
                                    @foreach ($person->consents as $consent)
                                        <tr>
                                            <td>{{ $consent->purpose->label() }}</td>
                                            <td>{{ \App\Http\Controllers\App\PersonConsentController::CHANNELS[$consent->channel] ?? $consent->channel }}</td>
                                            <td class="fs-13">{{ $consent->granted_at->format('d/m/Y H:i') }}<br>por {{ $consent->recordedBy?->name ?? '—' }}</td>
                                            <td>
                                                @if ($consent->isActive())
                                                    <span class="badge light badge-success">Ativo</span>
                                                @else
                                                    <span class="badge light badge-dark">Revogado {{ $consent->revoked_at->format('d/m/Y') }}</span>
                                                @endif
                                            </td>
                                            <td class="text-end">
                                                @if ($canUpdate && $consent->isActive())
                                                    <form method="POST" action="{{ route('app.people.consents.revoke', [$person, $consent]) }}" data-confirm="Revogar este consentimento? A pessoa deixará de ser contatada para esta finalidade.">
                                                        @csrf @method('PATCH')
                                                        <button type="submit" class="btn btn-xs btn-outline-danger">Revogar</button>
                                                    </form>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif

                    @if ($canUpdate)
                        <form method="POST" action="{{ route('app.people.consents.store', $person) }}" class="row g-2 align-items-end">
                            @csrf
                            <div class="col-md-4">
                                <label class="form-label" for="c-purpose">Finalidade</label>
                                <select id="c-purpose" name="purpose" class="form-control form-control-sm" required>
                                    @foreach (\App\Enums\ConsentPurpose::cases() as $purpose)
                                        <option value="{{ $purpose->value }}">{{ $purpose->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="c-channel">Canal</label>
                                <select id="c-channel" name="channel" class="form-control form-control-sm" required>
                                    @foreach (\App\Http\Controllers\App\PersonConsentController::CHANNELS as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="c-note">Observação</label>
                                <input type="text" id="c-note" name="note" class="form-control form-control-sm" maxlength="300">
                            </div>
                            <div class="col-md-2">
                                <button type="submit" class="btn btn-sm btn-primary w-100">Registrar</button>
                            </div>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection
