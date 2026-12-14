<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Task extends Model
{
    use BelongsToTenant;

    protected $fillable = ['title', 'type', 'due_at'];

    public const TYPES = ['call' => 'Ligar', 'followup' => 'Retorno', 'visit' => 'Visita', 'document' => 'Documento', 'other' => 'Outro'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'done_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (Task $t) => $t->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOverdue(): bool
    {
        return $this->done_at === null && $this->due_at->isPast();
    }
}
