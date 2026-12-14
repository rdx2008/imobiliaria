@extends('layouts.app')

@section('title', 'Pessoas duplicadas')
@section('subtitle', 'Fichas com o mesmo e-mail ou o mesmo nome. Confira antes de unir: a fusão pode ser desfeita por '.\App\Models\PersonMerge::UNDO_DAYS.' dias.')

@section('actions')
    <a href="{{ route('app.people.index') }}" class="btn btn-light btn-sm">Pessoas</a>
@endsection

@section('content')
    <div class="card">
        <div class="card-header border-0 pb-0"><h4 class="card-title">Possíveis duplicadas</h4></div>
        <div class="card-body">
            @forelse ($pairs as [$a, $b, $reason])
                <div class="d-flex flex-wrap justify-content-between align-items-center border-bottom py-2 gap-2">
                    <div>
                        <span class="badge light badge-warning me-1">{{ $reason }}</span>
                        @foreach ([$a, $b] as $p)
                            <a href="{{ route('app.people.show', $p) }}" class="text-black font-w600">{{ $p->name }}</a>
                            <span class="fs-12 text-muted">({{ \App\Support\Phone::format($p->phone) ?: 'sem telefone' }}{{ $p->email ? ' · '.$p->email : '' }}, desde {{ $p->created_at->format('d/m/Y') }})</span>@if ($loop->first) <span class="mx-1">e</span> @endif
                        @endforeach
                    </div>
                    <div class="d-flex gap-1">
                        <a href="{{ route('app.people.merge.preview', [$a, 'com' => $b->uuid]) }}" class="btn btn-light btn-xs">Manter a 1ª</a>
                        <a href="{{ route('app.people.merge.preview', [$b, 'com' => $a->uuid]) }}" class="btn btn-light btn-xs">Manter a 2ª</a>
                    </div>
                </div>
            @empty
                <p class="mb-0 text-muted">Nenhuma duplicada provável encontrada.</p>
            @endforelse
        </div>
    </div>

    <div class="card">
        <div class="card-header border-0 pb-0"><h4 class="card-title">Fusões recentes</h4></div>
        <div class="card-body">
            @forelse ($merges as $merge)
                <div class="d-flex flex-wrap justify-content-between align-items-center border-bottom py-2 gap-2">
                    <div class="fs-14">
                        <span class="text-black font-w600">{{ $merge->merged?->name }}</span> unida a
                        @if ($merge->keeper && ! $merge->keeper->trashed())
                            <a href="{{ route('app.people.show', $merge->keeper) }}">{{ $merge->keeper->name }}</a>
                        @else
                            {{ $merge->keeper?->name }}
                        @endif
                        <div class="fs-12 text-muted">por {{ $merge->mergedBy?->name ?? '—' }} em {{ $merge->created_at->format('d/m/Y H:i') }}
                            @if ($merge->undone_at) · <span class="text-danger">desfeita em {{ $merge->undone_at->format('d/m/Y H:i') }}</span>@endif
                        </div>
                    </div>
                    @if ($merge->canUndo())
                        <form method="POST" action="{{ route('app.people.merge.undo', $merge) }}" data-confirm="Desfazer a fusão? As duas fichas voltam a existir separadas.">
                            @csrf
                            <button type="submit" class="btn btn-outline-danger btn-xs">Desfazer (até {{ $merge->created_at->addDays(\App\Models\PersonMerge::UNDO_DAYS)->format('d/m') }})</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="mb-0 text-muted">Nenhuma fusão ainda.</p>
            @endforelse
        </div>
    </div>
@endsection
