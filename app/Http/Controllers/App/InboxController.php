<?php

namespace App\Http\Controllers\App;

use App\Actions\Messaging;
use App\Http\Controllers\Controller;
use App\Models\AiSession;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Caixa de entrada do WhatsApp. Conversas resolvidas por UUID dentro da
 * imobiliária; a policy aplica a carteira fechada (404 para conversa alheia).
 */
class InboxController extends Controller
{
    public const FILTERS = ['minhas' => 'Minhas', 'aguardando' => 'Aguardando', 'ia' => 'Com a IA', 'todas' => 'Todas'];

    public function index(Request $request, CurrentTenant $context): View
    {
        Gate::authorize('viewAny', Conversation::class);

        $actor = $context->membership();
        $filter = array_key_exists($request->query('filtro'), self::FILTERS) ? $request->query('filtro') : 'minhas';

        $conversations = Conversation::with(['person:id,uuid,name', 'lead:id,uuid,assigned_user_id', 'assignee:id,name'])
            ->visibleTo($actor)
            ->when($filter === 'minhas', fn ($q) => $q->where(fn ($q) => $q->where('assigned_user_id', $actor->user_id)
                ->orWhereHas('lead', fn ($l) => $l->where('assigned_user_id', $actor->user_id))))
            ->when($filter === 'aguardando', fn ($q) => $q->where('status', 'waiting_agent'))
            ->when($filter === 'ia', fn ($q) => $q->where('status', 'ai'))
            ->when($filter !== 'todas', fn ($q) => $q->where('status', '!=', 'closed'))
            ->orderByDesc('last_message_at')
            ->paginate(30)->withQueryString();

        $last = Message::whereIn('conversation_id', $conversations->pluck('id'))
            ->whereIn('id', fn ($q) => $q->selectRaw('max(id)')->from('messages')->whereIn('conversation_id', $conversations->pluck('id'))->groupBy('conversation_id'))
            ->get(['conversation_id', 'body', 'direction', 'sender_type'])->keyBy('conversation_id');

        return view('app.inbox.index', compact('conversations', 'filter', 'last'));
    }

    public function show(Conversation $conversation, Messaging $messaging): View
    {
        Gate::authorize('view', $conversation);

        $conversation->load(['person:id,uuid,name,phone', 'lead.assignee:id,name', 'lead.stage', 'number', 'assignee:id,name']);
        $messaging->markRead($conversation);

        $messages = Message::with('sender:id,name')->where('conversation_id', $conversation->id)
            ->latest('id')->limit(100)->get()->reverse()->values();

        $session = AiSession::where('conversation_id', $conversation->id)->latest('id')->first();

        return view('app.inbox.show', [
            'conversation' => $conversation,
            'messages' => $messages,
            'session' => $session,
            'templates' => MessageTemplate::where('approval_status', 'approved')->orderBy('name')->get(),
        ]);
    }

    public function reply(Request $request, Conversation $conversation, Messaging $messaging, CurrentTenant $context): RedirectResponse
    {
        Gate::authorize('reply', $conversation);

        $data = $request->validate(['body' => ['required', 'string', 'max:'.Messaging::MAX_BODY]]);

        // Responder tira a conversa da IA: o humano assume antes de escrever.
        if ($conversation->status !== 'with_agent') {
            $conversation = $messaging->takeOver($conversation, $context->membership());
        }

        $messaging->sendText($conversation, $data['body'], 'user', $context->membership());

        return redirect()->route('app.inbox.show', $conversation);
    }

    public function template(Request $request, Conversation $conversation, Messaging $messaging, CurrentTenant $context): RedirectResponse
    {
        Gate::authorize('reply', $conversation);

        $data = $request->validate([
            'template' => ['required', 'uuid'],
            'values' => ['array', 'max:10'],
            'values.*' => ['nullable', 'string', 'max:200'],
        ]);

        $template = MessageTemplate::where('uuid', $data['template'])->firstOrFail();

        if ($conversation->status !== 'with_agent') {
            $conversation = $messaging->takeOver($conversation, $context->membership());
        }

        $messaging->sendTemplate($conversation, $template, array_values($data['values'] ?? []), $context->membership());

        return redirect()->route('app.inbox.show', $conversation)->with('status', 'Template enviado.');
    }

    public function takeOver(Conversation $conversation, Messaging $messaging, CurrentTenant $context): RedirectResponse
    {
        Gate::authorize('reply', $conversation);

        $messaging->takeOver($conversation, $context->membership());

        return redirect()->route('app.inbox.show', $conversation)->with('status', 'Você assumiu a conversa.');
    }

    public function close(Conversation $conversation, Messaging $messaging): RedirectResponse
    {
        Gate::authorize('reply', $conversation);

        $messaging->close($conversation);

        return redirect()->route('app.inbox.index')->with('status', 'Conversa encerrada.');
    }
}
