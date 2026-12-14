<?php

namespace Tests\Feature\Security;

use App\Support\Ai\AiUnavailableException;
use App\Support\Ai\OpenAiClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class OpenAiClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.key' => 'sk-teste-123', 'services.openai.model' => 'gpt-5-mini', 'services.openai.effort' => 'low']);
        Http::preventStrayRequests();
    }

    private const TOOL = ['name' => 'get_property', 'description' => 'Detalhes', 'parameters' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string']]]];

    public function test_sends_system_first_and_tools_as_functions_and_parses_tool_calls(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                ['id' => 'call_9', 'type' => 'function', 'function' => ['name' => 'get_property', 'arguments' => '{"code":"AP0001"}']],
            ]]]],
            'usage' => ['prompt_tokens' => 321, 'completion_tokens' => 45],
        ])]);

        $reply = (new OpenAiClient)->complete('REGRAS', [['role' => 'user', 'content' => 'Oi']], [self::TOOL]);

        $this->assertSame('tool_use', $reply->stopReason);
        $this->assertSame([['id' => 'call_9', 'name' => 'get_property', 'input' => ['code' => 'AP0001']]], $reply->toolCalls);
        $this->assertSame('call_9', $reply->assistantMessage['tool_calls'][0]['id']);
        $this->assertSame([321, 45], [$reply->tokensIn, $reply->tokensOut]);

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer sk-teste-123')
                && $body['messages'][0] === ['role' => 'system', 'content' => 'REGRAS']
                && $body['messages'][1] === ['role' => 'user', 'content' => 'Oi']
                && $body['tools'][0] === ['type' => 'function', 'function' => self::TOOL]
                && $body['reasoning_effort'] === 'low'
                && $body['max_completion_tokens'] === 1500
                && ! isset($body['tool_choice']);
        });
    }

    public function test_plain_text_reply(): void
    {
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => ' Olá! ']]], 'usage' => []])]);

        $reply = (new OpenAiClient)->complete('s', [['role' => 'user', 'content' => 'Oi']], []);

        $this->assertSame(['end_turn', 'Olá!', []], [$reply->stopReason, $reply->text, $reply->toolCalls]);
        Http::assertSent(fn (Request $r) => ! isset($r->data()['tools']));
    }

    public function test_effort_is_omitted_when_blank(): void
    {
        config(['services.openai.effort' => '']);
        Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'ok']]]])]);

        (new OpenAiClient)->complete('s', [['role' => 'user', 'content' => 'Oi']], []);

        Http::assertSent(fn (Request $r) => ! array_key_exists('reasoning_effort', $r->data()));
    }

    public function test_refusal_filter_and_errors_become_unavailable_without_leaking_the_key(): void
    {
        Log::spy();

        foreach ([
            Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => null, 'refusal' => 'não posso']]]]),
            Http::response(['choices' => [['finish_reason' => 'content_filter', 'message' => ['content' => '']]]]),
            Http::response(['error' => ['code' => 'invalid_api_key', 'message' => 'Incorrect API key sk-teste-123']], 401),
            Http::response('x', 500),
        ] as $fake) {
            Http::fake(['*' => $fake]);

            try {
                (new OpenAiClient)->complete('s', [['role' => 'user', 'content' => 'Oi']], []);
                $this->fail('Deveria falhar.');
            } catch (AiUnavailableException $e) {
                $this->assertStringNotContainsString('sk-teste', $e->getMessage());
            }
        }

        Log::shouldNotHaveReceived('warning', fn ($m, $context = []) => str_contains(json_encode($context), 'sk-teste'));
    }

    public function test_without_key_no_request_is_made(): void
    {
        config(['services.openai.key' => null]);
        Http::fake();

        $this->expectException(AiUnavailableException::class);

        try {
            (new OpenAiClient)->complete('s', [['role' => 'user', 'content' => 'Oi']], []);
        } finally {
            Http::assertNothingSent();
        }
    }
}
