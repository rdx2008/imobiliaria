<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Visit extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const STATUSES = [
        'scheduled' => 'Agendada',
        'confirmed' => 'Confirmada',
        'done' => 'Realizada',
        'no_show' => 'Não compareceu',
        'cancelled' => 'Cancelada',
    ];

    /** Transições permitidas: de => [para]. */
    public const TRANSITIONS = [
        'scheduled' => ['confirmed', 'done', 'no_show', 'cancelled'],
        'confirmed' => ['done', 'no_show', 'cancelled'],
    ];

    protected function casts(): array
    {
        return ['scheduled_at' => 'datetime', 'confirmation_sent_at' => 'datetime', 'confirmed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (Visit $v) => $v->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isOpen(): bool
    {
        return isset(self::TRANSITIONS[$this->status]);
    }
}
