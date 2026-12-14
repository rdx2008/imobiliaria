<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Negócio fechado (proposta aceita). Valores em centavos. Nada aqui é
 * preenchível em massa: valor, comissão e situação mudam só pelo DealWorkflow.
 */
class Deal extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const STATUSES = ['open' => 'Aguardando assinatura', 'signed' => 'Assinado', 'paid' => 'Comissão paga', 'cancelled' => 'Cancelado'];

    /** Ação => [estados de origem, destino, rótulo]. Pago e cancelado são finais. */
    public const ACTIONS = [
        'sign' => [['open'], 'signed', 'Marcar como assinado'],
        'pay' => [['signed'], 'paid', 'Marcar comissão como paga'],
        'cancel' => [['open', 'signed'], 'cancelled', 'Cancelar negócio'],
    ];

    protected function casts(): array
    {
        return [
            'commission_percent' => 'decimal:2',
            'closed_at' => 'datetime', 'signed_at' => 'datetime', 'paid_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Deal $d) => $d->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class)->withTrashed();
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function splits(): HasMany
    {
        return $this->hasMany(CommissionSplit::class)->orderBy('id');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['open', 'signed'], true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function statusBadge(): string
    {
        return ['open' => 'warning', 'signed' => 'info', 'paid' => 'success', 'cancelled' => 'danger'][$this->status] ?? 'light';
    }
}
