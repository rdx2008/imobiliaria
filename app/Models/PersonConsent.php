<?php

namespace App\Models;

use App\Enums\ConsentPurpose;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;

/**
 * Consentimento LGPD. Registro de prova: nunca é apagado nem editado,
 * só revogado (revoked_at). Nova concessão gera nova linha.
 */
class PersonConsent extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'purpose' => ConsentPurpose::class,
            'granted_at' => 'datetime',
            'revoked_at' => 'datetime',
            'evidence' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PersonConsent $consent): void {
            $consent->uuid ??= (string) Str::uuid();
        });

        static::updating(function (PersonConsent $consent): void {
            $allowed = ['revoked_at', 'revoked_by_user_id', 'updated_at'];

            if (array_diff(array_keys($consent->getDirty()), $allowed) !== [] || $consent->getOriginal('revoked_at') !== null) {
                throw new LogicException('Consentimento só pode ser revogado uma vez; o restante é imutável.');
            }
        });

        static::deleting(fn () => throw new LogicException('Consentimento não pode ser apagado.'));
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }
}
