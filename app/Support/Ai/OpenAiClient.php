<?php

namespace App\Support\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * OpenAI pela API de Chat Completions (HTTP direto, sem SDK).
 *
 * - As mensagens já chegam no formato da API (user, assistant, tool); o
 *   prompt de sistema entra como primeira mensagem.
 * - Recusa ou filtro de conteúdo vira AiUnavailableException: a conversa
 *   passa para o corretor.
 * - Nada de dados do contato nem da chave no log; só o status do erro.
 */
class OpenAiClient implements AiClient
{
    public function complete(string $system, array $messages, array $tools, int $maxTokens = 1500): AiReply
    {
        $key = (string) config('services.openai.key');

        if ($key === '') {
            throw new AiUnavailableException('IA sem chave configurada.');
        }

        $payload = [
            'model' => (string) config('services.openai.model'),
            'messages' => [['role' => 'system', 'content' => $system], ...$messages],
            'max_completion_tokens' => $maxTokens,
        ];

        // Só modelos de raciocínio aceitam o parâmetro; deixe AI_EFFORT vazio nos demais.
        if (filled(config('services.openai.effort'))) {
            $payload['reasoning_effort'] = (string) config('services.openai.effort');
        }

        if ($tools !== []) {
            $payload['tools'] = array_map(fn (array $tool) => ['type' => 'function', 'function' => $tool], $tools);
        }

        try {
            $response = Http::withToken($key)
                ->baseUrl((string) config('services.openai.base_url'))
                ->timeout(60)->connectTimeout(10)
                ->retry(2, 500, fn ($e) => $e instanceof ConnectionException
                    || in_array($e->response?->status(), [429, 500, 502, 503], true), throw: false)
                ->acceptJson()
                ->post('chat/completions', $payload);
        } catch (ConnectionException $e) {
            Log::warning('Falha na chamada à IA', ['error' => 'conexão']);

            throw new AiUnavailableException('Serviço de IA indisponível.', previous: $e);
        }

        if ($response->failed()) {
            Log::warning('Falha na chamada à IA', ['status' => $response->status(), 'code' => $response->json('error.code')]);

            throw new AiUnavailableException('Serviço de IA indisponível.');
        }

        $choice = $response->json('choices.0');
        $message = $choice['message'] ?? null;

        if (! is_array($message) || ($choice['finish_reason'] ?? null) === 'content_filter' || filled($message['refusal'] ?? null)) {
            throw new AiUnavailableException('A IA recusou responder.');
        }

        $calls = [];

        foreach ($message['tool_calls'] ?? [] as $call) {
            if (($call['type'] ?? 'function') !== 'function') {
                continue;
            }

            $input = json_decode((string) ($call['function']['arguments'] ?? ''), true);
            $calls[] = ['id' => (string) $call['id'], 'name' => (string) $call['function']['name'], 'input' => is_array($input) ? $input : []];
        }

        $text = is_string($message['content'] ?? null) ? trim($message['content']) : '';

        $assistant = ['role' => 'assistant', 'content' => $message['content'] ?? null];

        if (! empty($message['tool_calls'])) {
            $assistant['tool_calls'] = $message['tool_calls'];
        }

        return new AiReply(
            stopReason: $calls !== [] ? 'tool_use' : 'end_turn',
            text: $text,
            toolCalls: $calls,
            assistantMessage: $assistant,
            tokensIn: (int) $response->json('usage.prompt_tokens', 0),
            tokensOut: (int) $response->json('usage.completion_tokens', 0),
        );
    }
}
