<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Tenant;
use App\Support\Ai\AiAgent;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Um turno da IA. Nunca dois ao mesmo tempo na mesma conversa: mensagens
 * seguidas do contato esperam o turno anterior e entram no histórico dele.
 */
class RunAiTurn implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public int $tenantId, public int $conversationId)
    {
        $this->onQueue('ai');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('conversation:'.$this->conversationId))->releaseAfter(5)->expireAfter(180)];
    }

    public function handle(CurrentTenant $context, AiAgent $agent): void
    {
        $context->runAs(Tenant::findOrFail($this->tenantId), function () use ($agent) {
            $conversation = Conversation::find($this->conversationId);

            if ($conversation) {
                $agent->run($conversation);
            }
        });
    }
}
