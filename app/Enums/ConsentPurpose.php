<?php

namespace App\Enums;

enum ConsentPurpose: string
{
    case Contact = 'contact';
    case Marketing = 'marketing';
    case DataProcessing = 'data_processing';

    public function label(): string
    {
        return match ($this) {
            self::Contact => 'Contato sobre imóveis',
            self::Marketing => 'Ofertas e novidades',
            self::DataProcessing => 'Tratamento de dados cadastrais',
        };
    }
}
