@extends('layouts.app')

@php($editing = $property->exists)
@php($address = old('address', $property->address ?? []))
@php($features = old('features', $property->features ?? []))

@section('title', $editing ? 'Editar '.$property->code : 'Novo imóvel')
@section('subtitle', $editing ? $property->title : 'O imóvel nasce como rascunho. Publique depois de conferir valores e fotos.')

@section('content')
    <form method="POST" action="{{ $editing ? route('app.properties.update', $property) : route('app.properties.store') }}" novalidate>
        @csrf
        @if ($editing) @method('PATCH') @endif

        <div class="row">
            <div class="col-xl-8">
                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Tipo e finalidade</h4></div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-12 mb-3">
                                <label class="form-label" for="title">Título do anúncio</label>
                                <input type="text" id="title" name="title" class="form-control" required minlength="5" maxlength="160"
                                       value="{{ old('title', $property->title) }}" placeholder="Ex.: Apartamento 3 quartos com varanda gourmet">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="type_id">Tipo</label>
                                <select id="type_id" name="type_id" class="form-control" required>
                                    @foreach ($types as $type)
                                        <option value="{{ $type->id }}" @selected((string) old('type_id', $property->type_id) === (string) $type->id)>{{ $type->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="purpose">Finalidade</label>
                                <select id="purpose" name="purpose" class="form-control" required>
                                    @foreach (\App\Enums\PropertyPurpose::cases() as $purpose)
                                        <option value="{{ $purpose->value }}" @selected(old('purpose', $property->purpose?->value) === $purpose->value)>{{ $purpose->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Valores</h4></div>
                    <div class="card-body">
                        <div class="row">
                            @foreach (['sale_price' => ['Preço de venda', 'sale_price_cents'], 'rent_price' => ['Aluguel mensal', 'rent_price_cents'], 'condo_fee' => ['Condomínio', 'condo_fee_cents'], 'iptu' => ['IPTU anual', 'iptu_cents']] as $field => [$label, $column])
                                <div class="col-md-3 col-6 mb-3">
                                    <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                                    <div class="input-group">
                                        <span class="input-group-text">R$</span>
                                        <input type="text" inputmode="decimal" id="{{ $field }}" name="{{ $field }}" class="form-control" maxlength="20"
                                               value="{{ old($field, \App\Support\Money::input($property->{$column})) }}" placeholder="0,00">
                                    </div>
                                </div>
                            @endforeach
                            @if ($editing)
                                <div class="col-12">
                                    <label class="form-label" for="price_change_reason">Motivo, se mudar o preço <span class="text-muted">(vai para o histórico)</span></label>
                                    <input type="text" id="price_change_reason" name="price_change_reason" class="form-control" maxlength="200" value="{{ old('price_change_reason') }}" placeholder="Ex.: proprietário aceitou reduzir após 60 dias">
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Características</h4></div>
                    <div class="card-body">
                        <div class="row">
                            @foreach (['area_useful' => 'Área útil (m²)', 'area_total' => 'Área total (m²)'] as $field => $label)
                                <div class="col-md-3 col-6 mb-3">
                                    <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                                    <input type="number" step="0.01" min="0" id="{{ $field }}" name="{{ $field }}" class="form-control" value="{{ old($field, $property->{$field}) }}">
                                </div>
                            @endforeach
                            @foreach (['bedrooms' => 'Quartos', 'suites' => 'Suítes', 'bathrooms' => 'Banheiros', 'parking' => 'Vagas', 'floor' => 'Andar'] as $field => $label)
                                <div class="col-md-2 col-4 mb-3">
                                    <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                                    <input type="number" min="0" max="{{ $field === 'floor' ? 300 : 99 }}" id="{{ $field }}" name="{{ $field }}" class="form-control" value="{{ old($field, $property->{$field}) }}">
                                </div>
                            @endforeach
                        </div>
                        <label class="form-label d-block">Comodidades</label>
                        <div class="row">
                            @foreach (\App\Models\Property::FEATURES as $code => $label)
                                <div class="col-md-3 col-6">
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="checkbox" name="features[]" id="feat-{{ $code }}" value="{{ $code }}" @checked(in_array($code, $features, true))>
                                        <label class="form-check-label" for="feat-{{ $code }}">{{ $label }}</label>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-3">
                            <label class="form-label" for="description">Descrição</label>
                            <textarea id="description" name="description" class="form-control" rows="6" maxlength="5000">{{ old('description', $property->description) }}</textarea>
                            @if ($editing)
                                <div class="d-flex align-items-center flex-wrap mt-2">
                                    @if (filled(config('services.openai.key')))
                                        {{-- Envia este mesmo formulário para a rota de sugestão: nada é salvo, o texto volta para revisão. --}}
                                        <button type="submit" class="btn btn-outline-primary btn-xs mr-2" formaction="{{ route('app.properties.describe', $property) }}">Sugerir descrição com IA</button>
                                        <small class="text-muted">Usa só as características, o bairro e a cidade. Substitui o texto do campo; revise antes de salvar.</small>
                                    @else
                                        <small class="text-muted">Sugestão de descrição com IA: disponível quando a chave da OpenAI estiver configurada.</small>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Endereço</h4></div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-3 mb-3">
                                <label class="form-label" for="zip">CEP</label>
                                <input type="text" id="zip" name="address[zip]" class="form-control" maxlength="9" value="{{ $address['zip'] ?? '' }}" placeholder="00000-000">
                            </div>
                            <div class="col-md-7 mb-3">
                                <label class="form-label" for="street">Rua</label>
                                <input type="text" id="street" name="address[street]" class="form-control" maxlength="160" value="{{ $address['street'] ?? '' }}">
                            </div>
                            <div class="col-md-2 mb-3">
                                <label class="form-label" for="number">Número</label>
                                <input type="text" id="number" name="address[number]" class="form-control" maxlength="20" value="{{ $address['number'] ?? '' }}">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label" for="complement">Complemento</label>
                                <input type="text" id="complement" name="address[complement]" class="form-control" maxlength="80" value="{{ $address['complement'] ?? '' }}">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label" for="neighborhood">Bairro</label>
                                <input type="text" id="neighborhood" name="address[neighborhood]" class="form-control" required maxlength="80" value="{{ $address['neighborhood'] ?? '' }}">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label" for="city">Cidade</label>
                                <input type="text" id="city" name="address[city]" class="form-control" required maxlength="80" value="{{ $address['city'] ?? '' }}">
                            </div>
                            <div class="col-md-2 mb-3">
                                <label class="form-label" for="state">UF</label>
                                <select id="state" name="address[state]" class="form-control" required>
                                    <option value=""></option>
                                    @foreach ($ufs as $uf)
                                        <option value="{{ $uf }}" @selected(($address['state'] ?? '') === $uf)>{{ $uf }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3 col-6 mb-3">
                                <label class="form-label" for="latitude">Latitude</label>
                                <input type="number" step="0.0000001" id="latitude" name="latitude" class="form-control" value="{{ old('latitude', $property->latitude) }}">
                            </div>
                            <div class="col-md-3 col-6 mb-3">
                                <label class="form-label" for="longitude">Longitude</label>
                                <input type="number" step="0.0000001" id="longitude" name="longitude" class="form-control" value="{{ old('longitude', $property->longitude) }}">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="show_address_level">No site, mostrar</label>
                                <select id="show_address_level" name="show_address_level" class="form-control">
                                    @foreach (['neighborhood' => 'Só bairro e cidade', 'street' => 'Rua, sem número', 'full' => 'Endereço completo'] as $value => $label)
                                        <option value="{{ $value }}" @selected(old('show_address_level', $property->show_address_level) === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl-4">
                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Proprietário e captação</h4></div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label" for="owner_person">Proprietário</label>
                            <select id="owner_person" name="owner_person" class="form-control">
                                <option value="">Não informado</option>
                                @php($currentOwner = old('owner_person', $property->ownerPerson?->uuid))
                                @if ($property->ownerPerson && ! $owners->contains('uuid', $property->ownerPerson->uuid))
                                    <option value="{{ $property->ownerPerson->uuid }}" selected>{{ $property->ownerPerson->name }}</option>
                                @endif
                                @foreach ($owners as $owner)
                                    <option value="{{ $owner->uuid }}" @selected($currentOwner === $owner->uuid)>{{ $owner->name }}</option>
                                @endforeach
                            </select>
                            <small class="d-block mt-1">Não está na lista? <a href="{{ route('app.people.create') }}" target="_blank" rel="noopener">Cadastre a pessoa</a> e recarregue.</small>
                        </div>

                        @if ($canManagePrivileged)
                            <div class="mb-3">
                                <label class="form-label" for="captured_by">Captador</label>
                                <select id="captured_by" name="captured_by" class="form-control">
                                    @php($currentCaptor = $property->captured_by_user_id ?? auth()->id())
                                    @foreach ($captors as $captor)
                                        <option value="{{ $captor->uuid }}" @selected(old('captured_by') ? old('captured_by') === $captor->uuid : $captor->user_id === $currentCaptor)>{{ $captor->user->name }} ({{ $captor->role->label() }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="commission_percent">Comissão (%)</label>
                                <input type="number" step="0.01" min="0" max="100" id="commission_percent" name="commission_percent" class="form-control" value="{{ old('commission_percent', $property->commission_percent) }}">
                            </div>
                        @endif

                        <div class="mb-3">
                            <label class="form-label" for="exclusivity_until">Exclusividade até</label>
                            <input type="date" id="exclusivity_until" name="exclusivity_until" class="form-control" value="{{ old('exclusivity_until', $property->exclusivity_until?->format('Y-m-d')) }}">
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="keys_location">Onde estão as chaves</label>
                            <input type="text" id="keys_location" name="keys_location" class="form-control" maxlength="120" value="{{ old('keys_location', $property->keys_location) }}">
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Site</h4></div>
                    <div class="card-body">
                        <input type="hidden" name="published_on_site" value="0">
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" id="published_on_site" name="published_on_site" value="1" @checked(old('published_on_site', $property->published_on_site))>
                            <label class="form-check-label" for="published_on_site">Mostrar no site quando estiver disponível</label>
                        </div>
                        @if ($canManagePrivileged)
                            <input type="hidden" name="highlight" value="0">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="highlight" name="highlight" value="1" @checked(old('highlight', $property->highlight))>
                                <label class="form-check-label" for="highlight">Destaque na página inicial</label>
                            </div>
                        @endif
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block mb-2">{{ $editing ? 'Salvar alterações' : 'Cadastrar rascunho' }}</button>
                <a href="{{ $editing ? route('app.properties.show', $property) : route('app.properties.index') }}" class="btn btn-light btn-block">Cancelar</a>
            </div>
        </div>
    </form>
@endsection
