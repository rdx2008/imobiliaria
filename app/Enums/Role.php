<?php

namespace App\Enums;

/**
 * Papéis dentro de uma imobiliária (tenant).
 * O papel de super admin da plataforma NÃO está aqui: ele é uma flag
 * separada no usuário e nunca é atribuível pelo painel da imobiliária.
 */
enum Role: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Agent = 'agent';
    case Finance = 'finance';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Dono',
            self::Manager => 'Gestor',
            self::Agent => 'Corretor',
            self::Finance => 'Financeiro',
        };
    }

    /** Papéis que um gestor pode convidar ou desativar. */
    public static function managedByManager(): array
    {
        return [self::Agent, self::Finance];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function requiresMfa(): bool
    {
        return in_array($this, [self::Owner, self::Manager], true);
    }
}
