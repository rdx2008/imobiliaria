<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Conversa de WhatsApp com um contato, por número da imobiliária.
 * A janela de 24 h da Meta (window_expires_at) diz se dá para mandar texto livre;
 * fora dela só template aprovado (S-39).
 */
class Conversation extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const STATUSES = [
        'ai' => 'Com a IA',
        'waiting_agent' => 'Aguardando corretor',
        'with_agent' => 'Em atendimento',
        'closed' => 'Encerrada',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'window_expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Conversation $c) => $c->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Carteira fechada, como nos leads: corretor vê só conversas atribuídas a ele
     * ou de leads dele. Financeiro não vê conversas.
     */
    public function scopeVisibleTo(Builder $query, TenantUser $actor): Builder
    {
        if ($actor->hasRole(Role::Owner, Role::Manager)) {
            return $query;
        }

        if ($actor->hasRole(Role::Agent)) {
            return $query->where(function (Builder $q) use ($actor) {
                $q->where('assigned_user_id', $actor->user_id)
                    ->orWhereHas('lead', fn (Builder $l) => $l->where('assigned_user_id', $actor->user_id));
            });
        }

        return $query->whereRaw('1 = 0');
    }

    public function number(): BelongsTo
    {
        return $this->belongsTo(WhatsappNumber::class, 'whatsapp_number_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function isWindowOpen(): bool
    {
        return $this->window_expires_at !== null && $this->window_expires_at->isFuture();
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function statusBadge(): string
    {
        return match ($this->status) {
            'ai' => 'info',
            'waiting_agent' => 'warning',
            'with_agent' => 'primary',
            default => 'dark',
        };
    }
}
