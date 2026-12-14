<?php

namespace App\Support\Ai;

/**
 * Uma chamada ao modelo. O laço de ferramentas fica no AiAgent; aqui só entra
 * e sai uma rodada. Implementações: AnthropicAiClient (produção) e, nos testes,
 * um cliente roteirizado.
 */
interface AiClient
{
    /**
     * @param  list<array{role: string, content: mixed}>  $messages
     * @param  list<array<string, mixed>>  $tools
     *
     * @throws AiUnavailableException
     */
    public function complete(string $system, array $messages, array $tools, int $maxTokens = 1500): AiReply;
}
