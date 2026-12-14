<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;
use App\Models\TenantUser;
use Closure;
use RuntimeException;

/**
 * Contexto do tenant da requisição ou do job atual.
 * Registrado como singleton (scoped) no container.
 */
class CurrentTenant
{
    private ?Tenant $tenant = null;

    private ?TenantUser $membership = null;

    public function set(Tenant $tenant, ?TenantUser $membership = null): void
    {
        $this->tenant = $tenant;
        $this->membership = $membership;
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->membership = null;
    }

    public function has(): bool
    {
        return $this->tenant !== null;
    }

    public function get(): Tenant
    {
        return $this->tenant ?? throw new RuntimeException('Nenhum tenant no contexto atual.');
    }

    public function id(): int
    {
        return $this->get()->id;
    }

    public function membership(): ?TenantUser
    {
        return $this->membership;
    }

    /**
     * Executa um callback no contexto de outro tenant e restaura o anterior.
     */
    public function runAs(Tenant $tenant, Closure $callback): mixed
    {
        [$previousTenant, $previousMembership] = [$this->tenant, $this->membership];
        $this->set($tenant);

        try {
            return $callback();
        } finally {
            $this->tenant = $previousTenant;
            $this->membership = $previousMembership;
        }
    }
}
