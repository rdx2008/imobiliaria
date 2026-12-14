<?php

namespace App\Enums;

enum PropertyPurpose: string
{
    case Sale = 'sale';
    case Rent = 'rent';
    case SaleRent = 'sale_rent';

    public function label(): string
    {
        return match ($this) {
            self::Sale => 'Venda',
            self::Rent => 'Locação',
            self::SaleRent => 'Venda e locação',
        };
    }

    public function forSale(): bool
    {
        return $this !== self::Rent;
    }

    public function forRent(): bool
    {
        return $this !== self::Sale;
    }
}
