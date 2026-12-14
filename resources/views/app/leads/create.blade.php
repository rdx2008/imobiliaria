@extends('layouts.app')

@section('title', 'Novo lead')
@section('subtitle', $isManager ? 'Cadastre o contato e escolha quem vai atender.' : 'O lead fica com você. Se o telefone já for de um cliente cadastrado, o lead é vinculado a ele.')

@section('content')
    <form method="POST" action="{{ route('app.leads.store') }}" novalidate>
        @csrf
        <div class="row">
            <div class="col-xl-8">
                <div class="card">
                    <div class="card-header border-0 pb-0"><h4 class="card-title">Contato</h4></div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label" for="person">Cliente já cadastrado</label>
                            <select id="person" name="person" class="form-control">
                                <option value="">Novo contato (preencha abaixo)</option>
                                @foreach ($people as $p)
                                    <option value="{{ $p->uuid }}" @selected(old('person') === $p->uuid)>{{ $p->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label" for="name">Nome</label>
                                <input type="text" id="name" name="name" class="form-control" maxlength="160" value="{{ old('name') }}">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label" for="phone">Telefone / WhatsApp</label>
                                <input type="tel" id="phone" name="phone" class="form-control" maxlength="20" value="{{ old('phone') }}" placeholder="(11) 98765-4321">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label" for="email">E-mail</label>
                                <input type="email" id="email" name="email" class="form-control" maxlength="255" value="{{ old('email') }}">
                            </div>
                        </div>
                        <label class="form-label" for="note">Primeira anotação</label>
                        <textarea id="note" name="note" class="form-control" rows="4" maxlength="2000" placeholder="O que o cliente procura, como chegou até nós…">{{ old('note') }}</textarea>
                    </div>
                </div>
            </div>
            <div class="col-xl-4">
                <div class="card">
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label" for="pipeline">Funil</label>
                            <select id="pipeline" name="pipeline" class="form-control" required>
                                @foreach ($pipelines as $p)
                                    <option value="{{ $p->uuid }}" @selected(old('pipeline') === $p->uuid)>{{ $p->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="source">Origem</label>
                            <select id="source" name="source" class="form-control">
                                <option value="">Não informada</option>
                                @foreach ($sources as $source)
                                    <option value="{{ $source->id }}" @selected((string) old('source') === (string) $source->id)>{{ $source->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="property">Imóvel de interesse</label>
                            <select id="property" name="property" class="form-control">
                                <option value="">Nenhum específico</option>
                                @foreach ($properties as $property)
                                    <option value="{{ $property->uuid }}" @selected(old('property', $preselectedProperty) === $property->uuid)>{{ $property->code }} · {{ \Illuminate\Support\Str::limit($property->title, 40) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="temperature">Temperatura</label>
                            <select id="temperature" name="temperature" class="form-control">
                                @foreach (\App\Models\Lead::TEMPERATURES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('temperature', 'warm') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        @if ($isManager)
                            <div class="mb-0">
                                <label class="form-label" for="assignee">Responsável</label>
                                <select id="assignee" name="assignee" class="form-control">
                                    <option value="roleta" @selected(old('assignee', 'roleta') === 'roleta')>Roleta automática (regras de distribuição)</option>
                                    <option value="nenhum" @selected(old('assignee') === 'nenhum')>Deixar sem responsável</option>
                                    @foreach ($members as $member)
                                        <option value="{{ $member->uuid }}" @selected(old('assignee') === $member->uuid)>{{ $member->user->name }} ({{ $member->role->label() }})</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    </div>
                </div>
                <button type="submit" class="btn btn-primary btn-block mb-2">Criar lead</button>
                <a href="{{ route('app.leads.index') }}" class="btn btn-light btn-block">Cancelar</a>
            </div>
        </div>
    </form>
@endsection
