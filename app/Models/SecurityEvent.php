<?php

namespace App\Models;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Trilha de auditoria de segurança. Append-only: a aplicação
 * insere, nunca altera nem apaga.
 */
class SecurityEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Eventos de segurança são imutáveis.'));
        static::deleting(fn () => throw new LogicException('Eventos de segurança são imutáveis.'));
    }

    public static function record(string $event, ?User $subject = null, array $meta = [], ?int $tenantId = null): self
    {
        $request = request();
        $context = app(CurrentTenant::class);

        $model = new self;
        $model->forceFill([
            'tenant_id' => $tenantId ?? ($context->has() ? $context->id() : null),
            'actor_id' => auth()->id(),
            'subject_user_id' => $subject?->id,
            'event' => $event,
            'ip_address' => $request?->ip(),
            'user_agent' => mb_substr((string) $request?->userAgent(), 0, 255),
            'meta' => $meta ?: null,
        ])->save();

        return $model;
    }
}
