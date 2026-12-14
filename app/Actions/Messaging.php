<?php

namespace App\Actions;

use App\Enums\ConsentPurpose;
use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Jobs\RunAiTurn;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiSession;
use App\Models\AiSetting;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Person;
use App\Models\PersonConsent;
use App\Models\Pipeline;
use App\Models\TenantUser;
use App\Models\WhatsappNumber;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Regras das conversas de WhatsApp. Recebe objetos já resolvidos dentro do
 * tenant (controller + policy, ou job no contexto da imobiliária).
 */
class Messaging
{
    public const MAX_BODY = 4000;

    public function __construct(private LeadWorkflow $leads) {}

    /**
     * Mensagem recebida pelo webhook. Idempotente pelo wamid (S-36).
     *
     * @param  array{id: string, from: string, type: string, timestamp?: string, text?: array{body?: string}}  $payload
     */
    public function receive(WhatsappNumber $number, array $payload, ?string $profileName): ?Message
    {
        $phone = Phone::normalize($payload['from'] ?? null);
        $wamid = (string) ($payload['id'] ?? '');

        if (! $phone || $wamid === '' || strlen($wamid) > 128) {
            return null;
        }

        if (Message::where('external_id', $wamid)->exists()) {
            return null;
        }

        $type = (string) ($payload['type'] ?? 'text');
        $body = $type === 'text'
            ? Str::limit(trim((string) ($payload['text']['body'] ?? '')), self::MAX_BODY, '')
            : (Message::TYPE_LABELS[$type] ?? '[mensagem não suportada]');
        $sentAt = isset($payload['timestamp']) && ctype_digit((string) $payload['timestamp'])
            ? CarbonImmutable::createFromTimestamp((int) $payload['timestamp'])
            : CarbonImmutable::now();

        try {
            [$message, $conversation] = DB::transaction(function () use ($number, $phone, $wamid, $type, $body, $sentAt, $profileName) {
                $person = $this->findOrCreatePerson($phone, $profileName);
                $settings = AiSetting::current();
                $aiOn = $settings->enabled && filled(config('services.openai.key'));

                $conversation = Conversation::where('whatsapp_number_id', $number->id)
                    ->where('contact_phone', $phone)->lockForUpdate()->first();

                if (! $conversation) {
                    $conversation = new Conversation;
                    $conversation->whatsapp_number_id = $number->id;
                    $conversation->person_id = $person->id;
                    $conversation->contact_phone = $phone;
                    $conversation->status = $aiOn ? 'ai' : 'waiting_agent';
                } elseif ($conversation->status === 'closed') {
                    $conversation->status = $aiOn ? 'ai' : 'waiting_agent';
                }

                $lead = $this->openLeadFor($person, $conversation->status === 'ai');
                $conversation->lead_id = $lead->id;
                $conversation->assigned_user_id ??= $lead->assigned_user_id;
                $conversation->last_message_at = now();
                $conversation->last_inbound_at = $sentAt;
                $conversation->window_expires_at = $sentAt->addDay();
                $conversation->unread_count++;
                $conversation->save();

                $message = new Message;
                $message->conversation_id = $conversation->id;
                $message->direction = 'in';
                $message->sender_type = 'contact';
                $message->type = $type;
                $message->body = $body;
                $message->external_id = $wamid;
                $message->status = 'received';
                $message->sent_at = $sentAt;
                $message->save();

                $lead->last_activity_at = now();
                $lead->save();

                return [$message, $conversation];
            });
        } catch (UniqueConstraintViolationException) {
            return null; // mesmo wamid chegando em paralelo
        }

        // Resposta a um pedido de confirmação de visita: trata aqui e a IA não entra.
        if ($type === 'text' && ($reply = app(VisitConfirmations::class)->handleReply($conversation, $body)) !== null) {
            $this->queue($conversation, 'system', null, 'text', $reply, null);

            return $message;
        }

        if ($conversation->status === 'ai') {
            RunAiTurn::dispatch($conversation->tenant_id, $conversation->id)->afterCommit();
        }

        return $message;
    }

    /** Status de entrega vindo do webhook (sent, delivered, read, failed). */
    public function updateStatus(string $wamid, string $status, ?array $errors = null): void
    {
        $order = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

        if (! in_array($status, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }

        $message = Message::where('external_id', $wamid)->where('direction', 'out')->first();

        if (! $message) {
            return;
        }

        // Nunca volta: "lido" não vira "entregue" se os eventos chegarem fora de ordem.
        if ($status !== 'failed' && ($order[$status] ?? 0) <= ($order[$message->status] ?? 0)) {
            return;
        }

        $message->status = $status;

        if ($status === 'failed') {
            $message->error = ['code' => $errors[0]['code'] ?? null, 'title' => Str::limit((string) ($errors[0]['title'] ?? ''), 120)];
        }

        $message->save();
    }

    /** Texto livre: só dentro da janela de 24 h (S-39). */
    public function sendText(Conversation $conversation, string $body, string $senderType, ?TenantUser $actor = null): Message
    {
        $body = trim($body);

        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Escreva a mensagem.']);
        }

        if (! $conversation->isWindowOpen()) {
            throw ValidationException::withMessages(['body' => 'A janela de 24 horas fechou. Use um template aprovado.']);
        }

        $message = $this->queue($conversation, $senderType, $actor, 'text', Str::limit($body, self::MAX_BODY, ''), null);

        if ($actor) {
            $this->countAsContact($conversation, $actor, $body);
        }

        return $message;
    }

    /** @param  list<string>  $values */
    public function sendTemplate(Conversation $conversation, MessageTemplate $template, array $values, TenantUser $actor): Message
    {
        if ($template->approval_status !== 'approved') {
            throw ValidationException::withMessages(['template' => 'Só templates aprovados pela Meta podem ser enviados.']);
        }

        $values = array_slice(array_map(fn ($v) => Str::limit(trim((string) $v), 200, ''), $values), 0, $template->variables);

        if (count(array_filter($values, 'strlen')) < $template->variables) {
            throw ValidationException::withMessages(['values' => 'Preencha todas as variáveis do template.']);
        }

        $message = $this->queue($conversation, 'user', $actor, 'template', $template->render($values), $template->name, $values);
        $this->countAsContact($conversation, $actor, '[template] '.$template->name);

        return $message;
    }

    /** O corretor (ou a gestão) assume a conversa; se estava com a IA, ela sai. */
    public function takeOver(Conversation $conversation, TenantUser $actor): Conversation
    {
        $handoffLead = DB::transaction(function () use ($conversation, $actor) {
            $conversation = Conversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $wasAi = $conversation->status === 'ai';

            if ($wasAi) {
                AiSession::where('conversation_id', $conversation->id)->where('status', 'active')
                    ->update(['status' => 'handed_off', 'handoff_reason' => 'agent_took_over', 'ended_at' => now()]);
            }

            $conversation->status = 'with_agent';
            $conversation->assigned_user_id = $actor->user_id;
            $conversation->unread_count = 0;
            $conversation->save();

            return $wasAi ? $conversation->lead : null;
        });

        if ($handoffLead) {
            $this->leads->handoffFromAi($handoffLead, null, 'agent_took_over');
        }

        return $conversation->refresh();
    }

    public function close(Conversation $conversation): Conversation
    {
        DB::transaction(function () use ($conversation) {
            AiSession::where('conversation_id', $conversation->id)->where('status', 'active')
                ->update(['status' => 'completed', 'ended_at' => now()]);

            $conversation->status = 'closed';
            $conversation->unread_count = 0;
            $conversation->save();
        });

        return $conversation;
    }

    public function markRead(Conversation $conversation): void
    {
        if ($conversation->unread_count > 0) {
            $conversation->unread_count = 0;
            $conversation->save();
        }
    }

    /** Usado pela IA e pelas mensagens automáticas: só grava e enfileira. */
    public function queue(Conversation $conversation, string $senderType, ?TenantUser $actor, string $type, string $body, ?string $templateName, array $values = []): Message
    {
        $message = DB::transaction(function () use ($conversation, $senderType, $actor, $type, $body, $templateName) {
            $message = new Message;
            $message->conversation_id = $conversation->id;
            $message->direction = 'out';
            $message->sender_type = $senderType;
            $message->sender_user_id = $actor?->user_id;
            $message->type = $type;
            $message->body = $body;
            $message->template_name = $templateName;
            $message->status = 'queued';
            $message->save();

            $conversation->last_message_at = now();
            $conversation->save();

            return $message;
        });

        SendWhatsAppMessage::dispatch($conversation->tenant_id, $message->id, $values)->afterCommit();

        return $message;
    }

    /** Mensagem do responsável conta como primeira resposta do lead. */
    private function countAsContact(Conversation $conversation, TenantUser $actor, string $body): void
    {
        $lead = $conversation->lead;

        if (! $lead || ! $lead->status->isOpen() || $lead->assigned_user_id !== $actor->user_id) {
            return;
        }

        if ($lead->first_responded_at === null) {
            $this->leads->interact($lead, LeadEventType::Whatsapp, Str::limit($body, 200), $actor);
        }
    }

    private function findOrCreatePerson(string $phone, ?string $profileName): Person
    {
        $person = Person::where('phone', $phone)->lockForUpdate()->first();

        if ($person) {
            return $person;
        }

        $name = Str::limit(trim(strip_tags((string) $profileName)), 80, '');

        $person = new Person([
            'name' => $name !== '' ? $name : 'Contato '.Phone::format($phone),
            'phone' => $phone,
            'kind' => ['prospect'],
            'source' => 'whatsapp',
        ]);
        $person->save();

        // Quem escreve primeiro autoriza o contato sobre o assunto (prova: a própria mensagem).
        $consent = new PersonConsent;
        $consent->person_id = $person->id;
        $consent->purpose = ConsentPurpose::Contact;
        $consent->channel = 'whatsapp';
        $consent->evidence = [
            'text' => 'Contato iniciado pelo interessado no WhatsApp.',
            'channel' => 'whatsapp',
        ];
        $consent->granted_at = now();
        $consent->save();

        return $person;
    }

    private function openLeadFor(Person $person, bool $aiHandling): Lead
    {
        $lead = Lead::where('person_id', $person->id)->whereIn('status', LeadStatus::openValues())
            ->latest('id')->first();

        if ($lead) {
            return $lead;
        }

        $pipeline = Pipeline::orderBy('id')->firstOrFail();
        $sourceId = LeadSource::where('kind', 'whatsapp')->value('id');

        return $this->leads->createFromChannel($person, $pipeline, $sourceId, $aiHandling);
    }
}
