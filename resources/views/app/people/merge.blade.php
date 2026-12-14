@extends('layouts.app')

@section('title', 'Unir fichas')
@section('subtitle', 'Confira o que vai acontecer antes de confirmar.')

@section('content')
    <div class="row">
        @foreach ([['Fica', $keeper, 'success'], ['Some (fica arquivada)', $merged, 'danger']] as [$label, $p, $color])
            <div class="col-md-6">
                <div class="card border border-{{ $color }}">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">{{ $label }}: {{ $p->name }}</h4></div>
                    <div class="card-body">
                        <dl class="row mb-0 fs-14">
                            <dt class="col-5">Telefone</dt><dd class="col-7">{{ \App\Support\Phone::format($p->phone) ?: '—' }}</dd>
                            <dt class="col-5">E-mail</dt><dd class="col-7 text-break">{{ $p->email ?? '—' }}</dd>
                            <dt class="col-5">Documento</dt><dd class="col-7">{{ $p->maskedDocument() ?? '—' }}</dd>
                            <dt class="col-5">Tipo</dt><dd class="col-7">{{ collect($p->kinds())->map->label()->implode(', ') ?: '—' }}</dd>
                            <dt class="col-5">Cadastro</dt><dd class="col-7">{{ $p->created_at->format('d/m/Y') }}</dd>
                        </dl>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="card">
        <div class="card-body">
            <p>Vão para <strong>{{ $keeper->name }}</strong>:
                {{ $counts['leads'] }} lead(s), {{ $counts['conversations'] }} conversa(s), {{ $counts['properties'] }} imóvel(is) como proprietário e {{ $counts['consents'] }} consentimento(s).</p>
            <p class="fs-13 text-muted">Telefone, e-mail, documento e nascimento só são copiados se estiverem vazios na ficha que fica. Nada já preenchido é sobrescrito. As observações são juntadas.</p>

            <form method="POST" action="{{ route('app.people.merge', $keeper) }}">
                @csrf
                <input type="hidden" name="com" value="{{ $merged->uuid }}">
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" id="confirm" name="confirm" value="1" required>
                    <label class="form-check-label" for="confirm">Confirmo que {{ $keeper->name }} e {{ $merged->name }} são a mesma pessoa.</label>
                </div>
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary">Unir fichas</button>
                    <a href="{{ route('app.people.duplicates') }}" class="btn btn-light">Cancelar</a>
                </div>
            </form>
        </div>
    </div>
@endsection
