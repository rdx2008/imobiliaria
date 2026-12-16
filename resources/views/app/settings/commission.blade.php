@extends('layouts.app')

@section('title', 'Divisão de comissão')
@section('subtitle', 'Regra aplicada automaticamente a cada negócio novo. Dá para ajustar negócio a negócio depois.')

@section('content')
    @php($fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ','))
    <div class="row">
        <div class="col-xl-6">
            <div class="card">
                <div class="card-body">
                    <form method="POST" action="{{ route('app.commission.update') }}" novalidate>
                        @csrf @method('PATCH')
                        <div class="form-group mb-3">
                            <label class="form-label" for="seller_percent">Vendedor (%)</label>
                            <input type="text" inputmode="decimal" id="seller_percent" name="seller_percent" maxlength="6" class="form-control @error('seller_percent') is-invalid @enderror" value="{{ old('seller_percent', $fmt($rule->seller_percent)) }}">
                            <small class="text-muted">Corretor responsável pelo lead quando a proposta é aceita.</small>
                            @error('seller_percent')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="form-group mb-3">
                            <label class="form-label" for="captor_percent">Captador (%)</label>
                            <input type="text" inputmode="decimal" id="captor_percent" name="captor_percent" maxlength="6" class="form-control @error('captor_percent') is-invalid @enderror" value="{{ old('captor_percent', $fmt($rule->captor_percent)) }}">
                            <small class="text-muted">Quem captou o imóvel.</small>
                            @error('captor_percent')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <p class="mb-3">Imobiliária: <strong>{{ $fmt($rule->agencyPercent()) }}%</strong> (o restante).</p>
                        <button type="submit" class="btn btn-primary">Salvar regra</button>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-xl-6">
            <div class="card">
                <div class="card-body fs-14">
                    <h5>Como a regra é aplicada</h5>
                    <ul class="mb-0 pl-3">
                        <li>Os percentuais são da comissão do negócio, não do valor do imóvel.</li>
                        <li>Sem corretor responsável, sem captador ou com a pessoa fora da equipe, a parte dela fica com a imobiliária.</li>
                        <li>Se o vendedor também for o captador, recebe as duas partes.</li>
                        <li>Mudar a regra não altera negócios já abertos.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
@endsection
