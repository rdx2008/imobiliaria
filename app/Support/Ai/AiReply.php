<?php

namespace App\Support\Ai;

/**
 * Resposta normalizada do modelo.
 *
 * $assistantMessage é a mensagem do assistente já no formato da API, para
 * ser reenviada sem alteração na próxima rodada do laço de ferramentas.
 */
final class AiReply
{
    /**
     * @param  list<array{id: string, name: string, input: array<string, mixed>}>  $toolCalls
     */
    public function __construct(
        public readonly string $stopReason,
        public readonly string $text,
        public readonly array $toolCalls,
        public readonly array $assistantMessage,
        public readonly int $tokensIn = 0,
        public readonly int $tokensOut = 0,
    ) {}
}
