<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PersonMerge extends Model
{
    use BelongsToTenant;

    public const UNDO_DAYS = 7;

    protected $fillable = [];

    protected $hidden = ['snapshot'];

    protected function casts(): array
    {
        return ['moved' => 'array', 'snapshot' => 'encrypted:array', 'undone_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (PersonMerge $m) => $m->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function keeper(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'keeper_id')->withTrashed();
    }

    public function merged(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'merged_id')->withTrashed();
    }

    public function mergedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merged_by_user_id');
    }

    public function canUndo(): bool
    {
        return $this->undone_at === null && $this->created_at->gt(now()->subDays(self::UNDO_DAYS));
    }
}
