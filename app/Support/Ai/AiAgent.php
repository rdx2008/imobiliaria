<?php

namespace App\Support\Ai;

use App\Actions\LeadWorkflow;
use App\Actions\Messaging;
use App\Models\AiSession;
use App\Models\AiSetting;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Um turno da IA numa conversa de WhatsApp (escopo 7.2).
 *
 * Minimização (S-49): o modelo recebe o primeiro nome do contato, as mensagens
 * e os resultados das ferramentas. Telefone, e-mail e documento nunca entram.
 * Qualquer falha passa a conversa para o corretor: o contato nunca fica sem resposta.
 */
class AiAgent
{
    public const HISTORY = 30;

    public const MAX_TOOL_ROUNDS = 4;

    public const HANDOFF_MESSAGE = 'Vou passar sua conversa para um dos nossos corretores. Ele continua o atendimento por aqui em instantes.';

    public function __construct(
        private AiClient $client,
        private Messaging $messaging,
        private LeadWorkflow $leads,
        private CurrentTenant $tenant,
    ) {}

    public function run(Conversation $conversation): void
    {
        $conversation->loadMissing(['lead', 'person']);

        if ($conversation->status !== 'ai' || ! $conversation->lead) {
            return;
        }

        $settings = AiSetting::current();

        if (! $settings->enabled) {
            $this->handoff($conversation, null, 'ai_unavailable', summarize: false);

            return;
        }

        $session = $this->session($conversation, $settings);

        if (! $session) {
            $this->handoff($conversation, null, 'quota', summarize: false);

            return;
        }

        $history = $this->history($conversation);

        if ($history === [] || end($history)['role'] !== 'user') {
            return; // nada novo do contato
        }

        $latest = (string) end($history)['content'];

        if (Guards::wantsHuman($latest, $settings)) {
            $this->handoff($conversation, $session, 'requested');

            return;
        }

        if (Guards::looksLikeInjection($latest) && ! $session->suspicious) {
            $session->suspicious = true;
            $session->save();
        }

        $tools = new AiTools($settings, $session, $conversation->lead);
        $messages = $history;
        $log = $session->tool_calls ?? [];
        $handoffReason = null;

        try {
            for ($round = 0; ; $round++) {
                $reply = $this->client->complete($this->systemPrompt($settings), $messages, $tools->definitions());
                $session->tokens_in += $reply->tokensIn;
                $session->tokens_out += $reply->tokensOut;

                if ($reply->toolCalls === [] || $reply->stopReason !== 'tool_use') {
                    break;
                }

                if ($round >= self::MAX_TOOL_ROUNDS) {
                    $handoffReason = 'tool';
                    break;
                }

                $results = [];

                foreach ($reply->toolCalls as $call) {
                    $output = $tools->run($call['name'], (array) $call['input']);
                    $log[] = ['tool' => $call['name'], 'input' => json_decode(AiTools::mask(json_encode($call['input'], JSON_UNESCAPED_UNICODE)), true), 'at' => now()->toIso8601String()];

                    if ($call['name'] === 'handoff') {
                        $handoffReason = 'tool';
                    }

                    $results[] = ['type' => 'tool_result', 'toolUseID' => $call['id'], 'content' => json_encode($output, JSON_UNESCAPED_UNICODE)];
                }

                if ($handoffReason) {
                    break;
                }

                $messages[] = ['role' => 'assistant', 'content' => $reply->assistantContent];
                $messages[] = ['role' => 'user', 'content' => $results];
            }
        } catch (AiUnavailableException) {
            $session->tool_calls = array_slice($log, -50);
            $session->save();
            $this->handoff($conversation, $session, 'error', summarize: false);

            return;
        }

        $session->tool_calls = array_slice($log, -50);
        $session->save();

        if ($handoffReason) {
            $this->handoff($conversation, $session, $handoffReason);

            return;
        }

        $text = trim($reply->text);
        $check = Guards::checkOutput($text, $session->shown_codes ?? [], $settings);

        if ($text === '' || $check['violation']) {
            $this->handoff($conversation, $session, 'guard');

            return;
        }

        if ($session->turns === 0 && ! Str::contains(Str::lower($text), 'assistente virtual')) {
            $text = $this->greeting($settings).' '.$text; // S-51: sempre se identificar
        }

        $this->messaging->queue($conversation, 'ai', null, 'text', Str::limit($text, Messaging::MAX_BODY, ''), null);

        $session->turns++;
        $session->save();

        if ($session->turns >= $settings->max_turns) {
            $this->handoff($conversation, $session, 'max_turns');
        }
    }

    /** Encerra a participação da IA e começa o prazo do corretor. */
    public function handoff(Conversation $conversation, ?AiSession $session, string $reason, bool $summarize = true): void
    {
        $summary = $session ? $this->summary($conversation, $session, $summarize) : null;

        $changed = DB::transaction(function () use ($conversation, $session, $reason, $summary) {
            $fresh = Conversation::whereKey($conversation->id)->lockForUpdate()->first();

            if (! $fresh || $fresh->status !== 'ai') {
                return false;
            }

            if ($session) {
                $session->status = 'handed_off';
                $session->handoff_reason = $reason;
                $session->summary = $summary;
                $session->ended_at = now();
                $session->save();
            }

            $fresh->status = 'waiting_agent';
            $fresh->save();

            return true;
        });

        if (! $changed) {
            return;
        }

        $conversation->refresh();

        if ($conversation->isWindowOpen()) {
            $this->messaging->queue($conversation, 'ai', null, 'text', self::HANDOFF_MESSAGE, null);
        }

        $lead = $conversation->lead;

        if ($lead) {
            if ($session?->qualification) {
                $lead->qualification = array_merge($lead->qualification ?? [], $session->qualification);
                $lead->save();
            }

            $this->leads->handoffFromAi($lead, $summary, $reason);
        }
    }

    private function session(Conversation $conversation, AiSetting $settings): ?AiSession
    {
        $active = AiSession::where('conversation_id', $conversation->id)->where('status', 'active')->latest('id')->first();

        if ($active) {
            return $active;
        }

        // Cota do mês (S-48): cada sessão nova consome uma conversa.
        if ($settings->usedThisMonth() >= $settings->monthly_quota) {
            return null;
        }

        $session = new AiSession;
        $session->conversation_id = $conversation->id;
        $session->lead_id = $conversation->lead_id;
        $session->save();

        return $session->refresh();
    }

    /** @return list<array{role: string, content: string}> */
    private function history(Conversation $conversation): array
    {
        $rows = Message::where('conversation_id', $conversation->id)->latest('id')->limit(self::HISTORY)->get()->reverse();
        $out = [];

        foreach ($rows as $message) {
            if ($message->status === 'failed') {
                continue;
            }

            $role = $message->direction === 'in' ? 'user' : 'assistant';
            $body = (string) $message->body;

            if ($out !== [] && $out[count($out) - 1]['role'] === $role) {
                $out[count($out) - 1]['content'] .= "\n".$body;
            } else {
                $out[] = ['role' => $role, 'content' => $body];
            }
        }

        while ($out !== [] && $out[0]['role'] !== 'user') {
            array_shift($out);
        }

        return $out;
    }

    private function systemPrompt(AiSetting $settings): string
    {
        $template = (string) file_get_contents(resource_path('prompts/whatsapp-assistant.md'));
        $tones = ['friendly' => 'simpático e acolhedor', 'formal' => 'cordial e formal', 'direct' => 'objetivo e direto'];

        return strtr($template, [
            '{persona}' => $settings->persona_name,
            '{agency}' => $this->tenant->get()->name,
            '{tone}' => $tones[$settings->tone] ?? $tones['friendly'],
            '{price_rule}' => $settings->may_quote_prices
                ? '- Pode informar os valores que as ferramentas devolverem.'
                : '- Não informe valores; diga que o corretor passa as condições.',
            '{visit_rule}' => $settings->may_schedule_visits
                ? '- Se a pessoa quiser visitar um imóvel que você mostrou, use request_visit com os horários que ela prefere; o corretor confirma.'
                : '- Não marque visitas; diga que o corretor combina o horário.',
            '{forbidden}' => implode(', ', $settings->forbidden_topics ?: ['nenhum além dos limites acima']),
        ]);
    }

    private function greeting(AiSetting $settings): string
    {
        if ($settings->greeting) {
            return $settings->greeting;
        }

        return 'Olá! Sou '.$settings->persona_name.', assistente virtual da '.$this->tenant->get()->name.'.';
    }

    /** Resumo para o corretor: pela IA quando possível, senão pela qualificação registrada. */
    private function summary(Conversation $conversation, AiSession $session, bool $useAi): ?string
    {
        $fallback = $this->summaryFromQualification($session);

        if (! $useAi || $session->turns === 0) {
            return $fallback;
        }

        $transcript = collect($this->history($conversation))
            ->map(fn ($m) => ($m['role'] === 'user' ? 'Interessado: ' : 'Assistente: ').$m['content'])
            ->implode("\n");

        try {
            $reply = $this->client->complete(
                'Você resume atendimentos de imobiliária para o corretor que vai assumir. Em português, até 6 linhas curtas: o que a pessoa procura (finalidade, tipo, região, quartos, valor), prazo e financiamento, imóveis mostrados com código, objeções e próximo passo. Não inclua telefone, e-mail ou documentos. Responda só com o resumo.',
                [['role' => 'user', 'content' => "Conversa:\n".$transcript]],
                [],
                600,
            );
            $session->tokens_in += $reply->tokensIn;
            $session->tokens_out += $reply->tokensOut;

            return $reply->text !== '' ? Str::limit(AiTools::mask($reply->text), 2000) : $fallback;
        } catch (AiUnavailableException) {
            return $fallback;
        }
    }

    private function summaryFromQualification(AiSession $session): ?string
    {
        $q = $session->qualification ?? [];
        $lines = array_filter([
            isset($q['purpose']) ? 'Finalidade: '.($q['purpose'] === 'rent' ? 'aluguel' : 'compra') : null,
            isset($q['budget_max']) ? 'Orçamento até R$ '.number_format((float) $q['budget_max'], 0, ',', '.') : null,
            ! empty($q['neighborhoods']) ? 'Regiões: '.implode(', ', (array) $q['neighborhoods']) : null,
            isset($q['bedrooms']) ? 'Quartos: '.$q['bedrooms'] : null,
            isset($q['timeline']) ? 'Prazo: '.$q['timeline'] : null,
            isset($q['financing']) ? 'Financiamento: '.($q['financing'] ? 'sim' : 'não') : null,
            isset($q['notes']) ? 'Notas: '.$q['notes'] : null,
            ! empty($session->shown_codes) ? 'Imóveis mostrados: '.implode(', ', $session->shown_codes) : null,
        ]);

        return $lines === [] ? null : implode("\n", $lines);
    }
}
