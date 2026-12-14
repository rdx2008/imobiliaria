<?php

namespace Tests\Support;

use App\Support\Ai\AiClient;
use App\Support\Ai\AiReply;
use App\Support\Ai\AiUnavailableException;

/**
 * Cliente de IA roteirizado para testes: devolve as respostas na ordem e
 * guarda tudo o que foi enviado ao "modelo" para conferência.
 */
class ScriptedAiClient implements AiClient
{
    /** @var list<array{system: string, messages: array, tools: array}> */
    public array $calls = [];

    /** @param  list<AiReply|\Throwable>  $script */
    public function __construct(private array $script = []) {}

    public static function text(string $text): AiReply
    {
        return new AiReply('end_turn', $text, [], ['role' => 'assistant', 'content' => $text], 100, 20);
    }

    /** @param  array<string, mixed>  $input */
    public static function tool(string $name, array $input, string $id = 'call_1'): AiReply
    {
        return new AiReply('tool_use', '', [['id' => $id, 'name' => $name, 'input' => $input]],
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($input)]]]], 100, 20);
    }

    public function push(AiReply|\Throwable $reply): void
    {
        $this->script[] = $reply;
    }

    public function complete(string $system, array $messages, array $tools, int $maxTokens = 1500): AiReply
    {
        $this->calls[] = ['system' => $system, 'messages' => $messages, 'tools' => $tools];

        $next = array_shift($this->script) ?? throw new AiUnavailableException('Roteiro acabou.');

        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }

    /** Tudo o que foi enviado ao modelo, serializado (para procurar vazamentos). */
    public function sent(): string
    {
        return json_encode($this->calls, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
