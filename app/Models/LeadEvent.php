<?php

namespace App\Models;

use App\Enums\LeadEventType;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Linha do tempo do lead: só inserção. */
class LeadEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'type' => LeadEventType::class,
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A linha do tempo do lead não pode ser alterada.'));
        static::deleting(fn () => throw new LogicException('A linha do tempo do lead não pode ser apagada.'));
    }

    public static function record(Lead $lead, LeadEventType $type, ?int $userId, array $payload = [], string $actorType = 'user'): self
    {
        $event = new self;
        $event->lead_id = $lead->id;
        $event->type = $type;
        $event->actor_type = $userId ? $actorType : 'system';
        $event->actor_id = $userId;
        $event->payload = $payload ?: null;
        $event->save();

        return $event;
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
