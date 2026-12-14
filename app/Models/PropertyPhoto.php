<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Foto de imóvel. O arquivo original é guardado em disco privado só até o
 * processamento, que reencoda a imagem (removendo EXIF/GPS) e apaga o original.
 */
class PropertyPhoto extends Model
{
    use BelongsToTenant;

    protected $fillable = ['caption'];

    protected function casts(): array
    {
        return [
            'is_cover' => 'boolean',
            'processed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PropertyPhoto $photo): void {
            $photo->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function isReady(): bool
    {
        return $this->status === 'ready';
    }
}
