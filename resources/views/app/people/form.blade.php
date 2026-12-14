@extends('layouts.app')

@php($editing = $person->exists)
@php($kinds = old('kind', $person->kind ?? []))

@section('title', $editing ? 'Editar '.$person->name : 'Nova pessoa')
@section('subtitle', 'Dados pessoais protegidos pela LGPD. O documento é guardado criptografado e nunca volta para a tela.')

@section('content')
    <form method="POST" action="{{ $editing ? route('app.people.update', $person) : route('app.people.store') }}" novalidate>
        @csrf
        @if ($editing) @method('PATCH') @endif

        <div class="row">
            <div class="col-xl-8">
                <div class="card">
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-8 mb-3">
                                <label class="form-label" for="name">Nome completo</label>
                                <input type="text" id="name" name="name" class="form-control" required minlength="2" maxlength="160" value="{{ old('name', $person->name) }}">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label" for="birth_date">Nascimento</label>
                                <input type="date" id="birth_date" name="birth_date" class="form-control" value="{{ old('birth_date', $person->birth_date?->format('Y-m-d')) }}">
                            </div>
                            <div class="col-md-12 mb-3">
                                <label class="form-label d-block">Tipo</label>
                                @foreach (\App\Enums\PersonKind::cases() as $kind)
                                    <div class="form-check form-check-inline">
                                        <input class="form-check-input" type="checkbox" name="kind[]" id="kind-{{ $kind->value }}" value="{{ $kind->value }}" @checked(in_array($kind->value, $kinds, true))>
                                        <label class="form-check-label" for="kind-{{ $kind->value }}">{{ $kind->label() }}</label>
                                    </div>
                                @endforeach
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="phone">Telefone / WhatsApp</label>
                                <input type="tel" id="phone" name="phone" class="form-control" maxlength="20" value="{{ old('phone', \App\Support\Phone::format($person->phone)) }}" placeholder="(11) 98765-4321">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="email">E-mail</label>
                                <input type="email" id="email" name="email" class="form-control" maxlength="255" value="{{ old('email', $person->email) }}">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="document">CPF ou CNPJ</label>
                                <input type="text" id="document" name="document" class="form-control" maxlength="18" autocomplete="off"
                                       placeholder="{{ $editing && $person->document_last4 ? 'Atual: '.$person->maskedDocument().' (deixe vazio para manter)' : '000.000.000-00' }}">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="source">Origem</label>
                                <input type="text" id="source" name="source" class="form-control" maxlength="40" value="{{ old('source', $person->source) }}" placeholder="Indicação, placa, portal…">
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="notes">Observações internas</label>
                                <textarea id="notes" name="notes" class="form-control" rows="4" maxlength="5000">{{ old('notes', $person->notes) }}</textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-4">
                @unless ($editing)
                    <div class="card">
                        <div class="card-header border-0 pb-0"><h4 class="card-title">LGPD</h4></div>
                        <div class="card-body">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="consent_contact" name="consent_contact" value="1" @checked(old('consent_contact'))>
                                <label class="form-check-label" for="consent_contact">A pessoa autorizou ser contatada sobre imóveis (presencialmente)</label>
                            </div>
                            <small class="d-block mt-2">Outros consentimentos e canais podem ser registrados na ficha da pessoa.</small>
                        </div>
                    </div>
                @endunless
                <button type="submit" class="btn btn-primary btn-block mb-2">{{ $editing ? 'Salvar alterações' : 'Cadastrar' }}</button>
                <a href="{{ $editing ? route('app.people.show', $person) : route('app.people.index') }}" class="btn btn-light btn-block">Cancelar</a>
            </div>
        </div>
    </form>
@endsection
