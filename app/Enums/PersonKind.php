<?php

namespace App\Enums;

enum PersonKind: string
{
    case Owner = 'owner';
    case Prospect = 'prospect';
    case Tenant = 'tenant';
    case Guarantor = 'guarantor';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Proprietário',
            self::Prospect => 'Interessado',
            self::Tenant => 'Inquilino',
            self::Guarantor => 'Fiador',
        };
    }
}
