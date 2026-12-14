<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Só o que um formulário pode preencher.
     * is_super_admin, is_active, password_changed_at e last_tenant_id
     * ficam de fora de propósito: mudam apenas por código explícito.
     */
    protected $fillable = ['name', 'email', 'phone', 'password'];

    protected $hidden = ['password', 'remember_token', 'is_super_admin', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'is_active' => 'boolean',
            'alert_email' => 'boolean',
            'alert_whatsapp' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            $user->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Vínculos com imobiliárias, sem escopo de tenant (uso interno de autenticação). */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantUser::class)->withoutGlobalScopes();
    }

    public function activeMembershipIn(int $tenantId): ?TenantUser
    {
        return $this->memberships()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereHas('tenant', fn ($q) => $q->whereIn('status', Tenant::USABLE_STATUSES))
            ->first();
    }

    /** Verificação em duas etapas ativa e confirmada. */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && filled($this->two_factor_secret);
    }

    public function roleIn(int $tenantId): ?Role
    {
        return $this->activeMembershipIn($tenantId)?->role;
    }
}
