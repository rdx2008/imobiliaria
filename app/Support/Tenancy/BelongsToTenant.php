<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Isola o model por tenant: escopo global em toda consulta e
 * preenchimento automático de tenant_id na criação.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function ($model): void {
            $context = app(CurrentTenant::class);

            if (! $context->has()) {
                throw new RuntimeException('Tentativa de criar '.static::class.' sem tenant no contexto.');
            }

            // Ignora qualquer tenant_id vindo de fora: o contexto manda.
            $model->tenant_id = $context->id();
        });

        static::updating(function ($model): void {
            if ($model->isDirty('tenant_id')) {
                throw new RuntimeException('tenant_id é imutável em '.static::class.'.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
