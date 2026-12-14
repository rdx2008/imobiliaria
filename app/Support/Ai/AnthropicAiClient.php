<?php

namespace App\Support\Ai;

use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaToolUseBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Illuminate\Support\Facades\Log;

/**
 * Claude pela SDK oficial da Anthropic.
 *
 * - Fallback de recusa ligado ("default"): se o classificador de segurança
 *   recusar, a própria API refaz o pedido em outro modelo.
 * - Esforço baixo por padrão: conversa de atendimento não precisa de mais.
 * - Nada de dados do contato no log; só o tipo do erro.
 */
class AnthropicAiClient implements AiClient
{
    public function complete(string $system, array $messages, array $tools, int $maxTokens = 1500): AiReply
    {
        $key = (string) config('services.anthropic.key');

        if ($key === '') {
            throw new AiUnavailableException('IA sem chave configurada.');
        }

        try {
            $client = new Client(apiKey: $key, requestOptions: ['timeout' => 60.0, 'maxRetries' => 2]);

            $response = $client->beta->messages->create(
                maxTokens: $maxTokens,
                messages: $messages,
                model: (string) config('services.anthropic.model'),
                system: $system,
                tools: $tools === [] ? null : $tools,
                outputConfig: ['effort' => (string) config('services.anthropic.effort', 'low')],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AnthropicException $e) {
            Log::warning('Falha na chamada à IA', ['error' => class_basename($e)]);

            throw new AiUnavailableException('Serviço de IA indisponível.', previous: $e);
        }

        if ($response->stopReason === 'refusal') {
            throw new AiUnavailableException('A IA recusou responder.');
        }

        $text = '';
        $calls = [];

        foreach ($response->content as $block) {
            if ($block instanceof BetaTextBlock) {
                $text .= $block->text;
            } elseif ($block instanceof BetaToolUseBlock) {
                $calls[] = ['id' => $block->id, 'name' => $block->name, 'input' => $block->input];
            }
        }

        return new AiReply(
            stopReason: (string) $response->stopReason,
            text: trim($text),
            toolCalls: $calls,
            assistantContent: $response->content,
            tokensIn: $response->usage->inputTokens,
            tokensOut: $response->usage->outputTokens,
        );
    }
}
