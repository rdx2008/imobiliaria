<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Histórico de preço: só inserção. */
class PropertyPriceHistory extends Model
{
    use BelongsToTenant;

    protected $table = 'property_price_history';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Histórico de preço não pode ser alterado.'));
        static::deleting(fn () => throw new LogicException('Histórico de preço não pode ser apagado.'));
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
