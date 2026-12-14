<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Aviso ao corretor dentro da imobiliária. Sempre lido só pelo próprio destinatário. */
class AgentAlert extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'channels' => 'array'];
    }

    protected static function booted(): void
    {
        static::creating(fn (AgentAlert $a) => $a->uuid ??= (string) Str::uuid());
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
