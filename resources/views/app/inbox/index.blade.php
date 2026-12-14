@extends('layouts.app')

@section('title', 'Conversas')
@section('subtitle', 'WhatsApp da imobiliária')

@section('content')
    <div class="d-flex flex-wrap gap-2 mb-3">
        @foreach (\App\Http\Controllers\App\InboxController::FILTERS as $key => $label)
            <a href="{{ route('app.inbox.index', ['filtro' => $key]) }}" class="btn btn-sm {{ $filter === $key ? 'btn-primary' : 'btn-light' }}">{{ $label }}</a>
        @endforeach
    </div>

    <div class="card">
        <div class="card-body p-0">
            @forelse ($conversations as $conversation)
                @php($preview = $last->get($conversation->id))
                <a href="{{ route('app.inbox.show', $conversation) }}" class="inbox-row {{ $conversation->unread_count ? 'is-unread' : '' }}">
                    <div class="inbox-row-main">
                        <div class="d-flex align-items-center gap-2">
                            <span class="font-w600 text-black">{{ $conversation->person->name }}</span>
                            <span class="badge light badge-{{ $conversation->statusBadge() }}">{{ $conversation->statusLabel() }}</span>
                            @if ($conversation->unread_count)
                                <span class="badge badge-danger">{{ $conversation->unread_count }}</span>
                            @endif
                        </div>
                        <div class="fs-13 text-muted text-truncate">
                            @if ($preview)
                                {{ $preview->direction === 'in' ? '' : ($preview->sender_type === 'ai' ? 'IA: ' : 'Você: ') }}{{ \Illuminate\Support\Str::limit($preview->body, 90) }}
                            @endif
                        </div>
                    </div>
                    <div class="text-end fs-12 text-muted">
                        <div>{{ $conversation->last_message_at?->diffForHumans() }}</div>
                        <div>{{ $conversation->assignee?->name ?? 'Sem responsável' }}</div>
                        @unless ($conversation->isWindowOpen())
                            <div class="text-warning">Janela fechada</div>
                        @endunless
                    </div>
                </a>
            @empty
                <div class="p-4 text-muted">Nenhuma conversa neste filtro.</div>
            @endforelse
        </div>
    </div>

    {{ $conversations->links() }}
@endsection
