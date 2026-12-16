<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Regra padrão de divisão de comissão da imobiliária, aplicada a cada negócio novo.
 * Vendedor = corretor responsável pelo lead; captador = quem captou o imóvel;
 * a imobiliária fica com o restante e com a parte de quem não estiver mais na equipe.
 */
class CommissionRule extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['seller_percent' => 'decimal:2', 'captor_percent' => 'decimal:2'];
    }

    /** Regra da imobiliária atual, ou uma regra vazia (tudo com a imobiliária) sem gravar nada. */
    public static function current(): self
    {
        return self::first() ?? (new self)->forceFill(['seller_percent' => '0.00', 'captor_percent' => '0.00']);
    }

    public function agencyPercent(): string
    {
        return number_format((10000 - self::hundredths($this->seller_percent) - self::hundredths($this->captor_percent)) / 100, 2, '.', '');
    }

    public static function hundredths(null|string|float $percent): int
    {
        return (int) round(((float) $percent) * 100);
    }
}
