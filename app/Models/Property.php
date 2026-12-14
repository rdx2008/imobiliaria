<?php

namespace App\Models;

use App\Enums\PropertyPurpose;
use App\Enums\PropertyStatus;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Imóvel. Campos fora do $fillable só mudam por código explícito:
 * - status: ChangePropertyStatus (máquina de estados).
 * - code, slug: gerados na criação.
 * - captured_by_user_id, commission_percent, highlight: só dono e gestor (SaveProperty).
 * - owner_person_id: validado contra as pessoas visíveis ao usuário (SaveProperty).
 */
class Property extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $fillable = [
        'title', 'purpose', 'type_id',
        'sale_price_cents', 'rent_price_cents', 'condo_fee_cents', 'iptu_cents',
        'area_total', 'area_useful', 'bedrooms', 'suites', 'bathrooms', 'parking', 'floor',
        'features', 'description', 'address', 'latitude', 'longitude', 'show_address_level',
        'exclusivity_until', 'keys_location', 'published_on_site',
    ];

    /** Comodidades aceitas (lista fechada: nada livre vai para o site). */
    public const FEATURES = [
        'piscina' => 'Piscina',
        'churrasqueira' => 'Churrasqueira',
        'academia' => 'Academia',
        'portaria_24h' => 'Portaria 24h',
        'elevador' => 'Elevador',
        'varanda' => 'Varanda',
        'varanda_gourmet' => 'Varanda gourmet',
        'playground' => 'Playground',
        'salao_festas' => 'Salão de festas',
        'mobiliado' => 'Mobiliado',
        'ar_condicionado' => 'Ar-condicionado',
        'aceita_pet' => 'Aceita pet',
        'quintal' => 'Quintal',
        'energia_solar' => 'Energia solar',
    ];

    protected function casts(): array
    {
        return [
            'purpose' => PropertyPurpose::class,
            'status' => PropertyStatus::class,
            'features' => 'array',
            'address' => 'array',
            'area_total' => 'decimal:2',
            'area_useful' => 'decimal:2',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'commission_percent' => 'decimal:2',
            'exclusivity_until' => 'date',
            'published_on_site' => 'boolean',
            'highlight' => 'boolean',
            'status_changed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Property $property): void {
            $property->uuid ??= (string) Str::uuid();
            $property->status ??= PropertyStatus::Draft;
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(PropertyType::class, 'type_id');
    }

    public function ownerPerson(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'owner_person_id');
    }

    public function capturedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'captured_by_user_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(PropertyPhoto::class)->orderBy('position')->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(PropertyDocument::class)->latest('id');
    }

    public function priceHistory(): HasMany
    {
        return $this->hasMany(PropertyPriceHistory::class)->latest('created_at')->latest('id');
    }

    public function addressLine(): string
    {
        $a = $this->address ?? [];

        return collect([
            trim(($a['street'] ?? '').' '.($a['number'] ?? '')),
            $a['neighborhood'] ?? null,
            isset($a['city']) ? $a['city'].(isset($a['state']) ? '/'.$a['state'] : '') : null,
        ])->filter()->implode(' · ');
    }
}
