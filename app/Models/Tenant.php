<?php

namespace App\Models;

use App\Actions\ProvisionTenantDefaults;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Tenant extends Model
{
    use HasFactory, SoftDeletes;

    public const USABLE_STATUSES = ['trial', 'active', 'past_due'];

    /** status e trial_ends_at não são preenchíveis por formulário. */
    protected $fillable = ['name', 'slug'];

    protected function casts(): array
    {
        return ['trial_ends_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            $tenant->uuid ??= (string) Str::uuid();
        });

        // Toda imobiliária nasce com funis, origens e motivos de perda padrão.
        static::created(fn (Tenant $tenant) => app(ProvisionTenantDefaults::class)->handle($tenant));
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function isUsable(): bool
    {
        return in_array($this->status, self::USABLE_STATUSES, true);
    }

    public function members(): HasMany
    {
        return $this->hasMany(TenantUser::class)->withoutGlobalScopes();
    }
}
