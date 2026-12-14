<?php

namespace App\Actions;

use App\Enums\LeadEventType;
use App\Models\AgentAlert;
use App\Models\Conversation;
use App\Models\LeadEvent;
use App\Models\MessageTemplate;
use App\Models\Visit;
use App\Models\WhatsappNumber;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Confirmação de visita pelo WhatsApp.
 *
 * - Ao agendar, o interessado recebe o template "confirmar_visita" (precisa
 *   estar aprovado na Meta; sem ele nada é enviado).
 * - Se ele responder SIM, a visita fica confirmada; se responder NÃO, o
 *   corretor é avisado. Só vale para quem recebeu o pedido, e só para a
 *   própria visita: a resposta é casada pelo telefone da conversa.
 * - A mensagem leva o primeiro nome, a data e o código do imóvel. Nada de endereço.
 */
class VisitConfirmations
{
    public const TEMPLATE = 'confirmar_visita';

    /** Intervalo mínimo entre dois pedidos para a mesma visita. */
    public const RESEND_MINUTES = 60;

    private const YES = ['sim', 's', 'confirmo', 'confirmado', 'confirmada', 'confirmar', 'ok', 'pode confirmar'];

    private const NO = ['nao', 'n', 'nao posso', 'nao vou', 'cancelar', 'cancela', 'desmarcar', 'remarcar'];

    public function __construct(private Messaging $messaging) {}

    /** Motivo de não poder enviar, ou null se pode. */
    public function blocker(Visit $visit): ?string
    {
        $visit->loadMissing(['lead.person', 'property']);

        return match (true) {
            ! in_array($visit->status, ['scheduled'], true) => 'A visita não está mais aguardando confirmação.',
            $visit->scheduled_at->isPast() => 'A visita já passou.',
            ! Phone::normalize($visit->lead?->person?->phone) => 'O contato não tem telefone.',
            ! WhatsappNumber::where('status', 'active')->exists() => 'Nenhum número de WhatsApp conectado.',
            ! $this->template() => 'O template "'.self::TEMPLATE.'" ainda não foi aprovado pela Meta.',
            $visit->confirmation_sent_at?->gt(now()->subMinutes(self::RESEND_MINUTES)) => 'O pedido de confirmação já foi enviado há pouco.',
            default => null,
        };
    }

    /** Envia o pedido de confirmação. Devolve false (sem erro) quando não há como enviar. */
    public function request(Visit $visit): bool
    {
        return DB::transaction(function () use ($visit) {
            $visit = Visit::with(['lead.person', 'property'])->whereKey($visit->id)->lockForUpdate()->first();

            if (! $visit || $this->blocker($visit)) {
                return false;
            }

            $person = $visit->lead->person;
            $phone = Phone::normalize($person->phone);
            $number = WhatsappNumber::where('status', 'active')->orderByDesc('is_default')->first();

            $conversation = Conversation::where('whatsapp_number_id', $number->id)->where('contact_phone', $phone)->lockForUpdate()->first();

            if (! $conversation) {
                $conversation = new Conversation;
                $conversation->whatsapp_number_id = $number->id;
                $conversation->person_id = $person->id;
                $conversation->contact_phone = $phone;
                $conversation->lead_id = $visit->lead_id;
                $conversation->assigned_user_id = $visit->user_id;
                $conversation->status = 'with_agent';
                $conversation->save();
            }

            $template = $this->template();
            $values = [
                Str::of($person->name)->trim()->explode(' ')->first() ?: 'tudo bem',
                $visit->scheduled_at->format('d/m').' às '.$visit->scheduled_at->format('H:i').' (imóvel '.$visit->property->code.')',
            ];

            $this->messaging->queue($conversation, 'system', null, 'template', $template->render($values), $template->name, $values);

            $visit->confirmation_sent_at = now();
            $visit->save();

            return true;
        });
    }

    /**
     * Resposta do contato numa conversa. Devolve o texto de retorno quando a
     * mensagem foi tratada como resposta a um pedido de confirmação.
     */
    public function handleReply(Conversation $conversation, string $body): ?string
    {
        $answer = $this->classify($body);

        if ($answer === null || ! $conversation->person_id) {
            return null;
        }

        return DB::transaction(function () use ($conversation, $answer) {
            // Só visita futura, aguardando, que recebeu pedido, de um lead desta pessoa.
            $visit = Visit::with(['lead.person', 'property'])
                ->where('status', 'scheduled')->whereNotNull('confirmation_sent_at')->where('scheduled_at', '>', now())
                ->whereHas('lead', fn ($q) => $q->where('person_id', $conversation->person_id))
                ->orderBy('scheduled_at')->lockForUpdate()->first();

            if (! $visit) {
                return null;
            }

            $first = Str::of($visit->lead->person->name)->trim()->explode(' ')->first();
            $when = $visit->scheduled_at->format('d/m H:i');

            if ($answer) {
                $visit->status = 'confirmed';
                $visit->confirmed_at = now();
                $visit->confirmed_via = 'whatsapp';
                $visit->save();

                LeadEvent::record($visit->lead, LeadEventType::VisitUpdated, null, [
                    'property' => $visit->property->code, 'status' => 'Confirmada pelo WhatsApp',
                ]);
                $this->alert($visit, "{$first} confirmou a visita de {$when}");

                return 'Visita confirmada para '.$visit->scheduled_at->format('d/m').' às '.$visit->scheduled_at->format('H:i').'. Até lá!';
            }

            // Não cancela sozinho: quem decide remarcar ou cancelar é o corretor.
            $this->alert($visit, "{$first} disse que não pode ir à visita de {$when}");

            return 'Tudo bem, avisei o corretor. Ele fala com você por aqui para remarcar.';
        });
    }

    private function template(): ?MessageTemplate
    {
        return MessageTemplate::where('name', self::TEMPLATE)->where('approval_status', 'approved')->first();
    }

    /** true = sim, false = não, null = outra coisa. Só respostas curtas e inequívocas. */
    private function classify(string $body): ?bool
    {
        $text = trim(preg_replace('/[^a-z ]/', '', Str::ascii(Str::lower($body))) ?? '');

        if ($text === '' || mb_strlen($text) > 20) {
            return null;
        }

        return match (true) {
            in_array($text, self::YES, true) => true,
            in_array($text, self::NO, true) => false,
            default => null,
        };
    }

    private function alert(Visit $visit, string $title): void
    {
        $alert = new AgentAlert;
        $alert->user_id = $visit->user_id;
        $alert->lead_id = $visit->lead_id;
        $alert->kind = 'visit';
        $alert->title = Str::limit($title, 160, '');
        $alert->channels = []; // só no sino
        $alert->save();
    }
}
