<?php

namespace App\Support\Ai;

/**
 * Resposta normalizada do modelo.
 *
 * $assistantContent volta como veio, para ser reenviado sem alteração na
 * próxima rodada do laço (blocos de raciocínio precisam voltar intactos).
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
        public readonly mixed $assistantContent,
        public readonly int $tokensIn = 0,
        public readonly int $tokensOut = 0,
    ) {}
}
