<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Proposal extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const STATUSES = [
        'draft' => 'Rascunho',
        'sent' => 'Enviada ao proprietário',
        'countered' => 'Contraproposta',
        'accepted' => 'Aceita',
        'rejected' => 'Recusada',
        'expired' => 'Expirada',
    ];

    /** Ação => [estados de origem, destino]. */
    public const ACTIONS = [
        'send' => [['draft'], 'sent', 'Marcar como enviada'],
        'accept' => [['sent'], 'accepted', 'Aceita'],
        'reject' => [['sent'], 'rejected', 'Recusada'],
        'counter' => [['sent'], 'countered', 'Contraproposta'],
        'expire' => [['draft', 'sent'], 'expired', 'Expirou'],
    ];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'decided_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (Proposal $p) => $p->uuid ??= (string) Str::uuid());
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

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_proposal_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** @return list<string> */
    public function availableActions(): array
    {
        return array_keys(array_filter(self::ACTIONS, fn ($a) => in_array($this->status, $a[0], true)));
    }
}
