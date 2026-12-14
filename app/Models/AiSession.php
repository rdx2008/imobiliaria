<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Uma sessão de atendimento da IA com um contato. Cada sessão consome 1 da cota do mês. */
class AiSession extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const HANDOFF_REASONS = [
        'requested' => 'O contato pediu um atendente',
        'tool' => 'A IA encaminhou',
        'max_turns' => 'Limite de mensagens da IA',
        'guard' => 'Resposta bloqueada pelas regras',
        'quota' => 'Cota de IA do mês esgotada',
        'error' => 'Falha no serviço de IA',
        'ai_unavailable' => 'IA não configurada',
        'agent_took_over' => 'Corretor assumiu',
    ];

    protected function casts(): array
    {
        return [
            'tool_calls' => 'array',
            'qualification' => 'array',
            'shown_codes' => 'array',
            'suspicious' => 'boolean',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (AiSession $s) {
            $s->uuid ??= (string) Str::uuid();
            $s->started_at ??= now();
        });
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
