<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Vínculo usuário x imobiliária, com o papel.
 * O papel NUNCA é preenchível em massa: só muda pela ChangeMemberRole.
 */
class TenantUser extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = ['receives_leads'];

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'is_active' => 'boolean',
            'receives_leads' => 'boolean',
            'lead_weight' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (TenantUser $member): void {
            $member->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function hasRole(Role ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }
}
