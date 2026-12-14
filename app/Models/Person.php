<?php

namespace App\Models;

use App\Enums\PersonKind;
use App\Enums\Role;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Pessoa (proprietário, interessado, inquilino, fiador).
 * O documento (CPF/CNPJ) é criptografado em repouso, só de escrita pela interface
 * e exibido mascarado. Corretor só enxerga as pessoas que cadastrou, que são
 * proprietárias de imóveis captados por ele ou que são contato de leads atribuídos
 * a ele (scopeVisibleTo).
 */
class Person extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $table = 'people';

    protected $fillable = ['kind', 'name', 'email', 'phone', 'birth_date', 'notes', 'source'];

    protected $hidden = ['document'];

    protected function casts(): array
    {
        return [
            'kind' => 'array',
            'document' => 'encrypted',
            'birth_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Person $person): void {
            $person->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Grava o documento só com dígitos e guarda os 4 últimos para exibição. */
    public function setDocument(?string $document): void
    {
        $digits = preg_replace('/\D/', '', (string) $document);

        $this->document = $digits !== '' ? $digits : null;
        $this->document_last4 = $digits !== '' ? substr($digits, -4) : null;
    }

    public function maskedDocument(): ?string
    {
        return $this->document_last4 ? '•••.•••.•'.substr($this->document_last4, 0, 2).'-'.substr($this->document_last4, 2) : null;
    }

    /** @return list<PersonKind> */
    public function kinds(): array
    {
        return array_values(array_filter(array_map(fn ($k) => PersonKind::tryFrom($k), $this->kind ?? [])));
    }

    public function scopeVisibleTo(Builder $query, TenantUser $actor): Builder
    {
        if (! $actor->hasRole(Role::Agent)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($actor) {
            $q->where('created_by_user_id', $actor->user_id)
                ->orWhereIn('id', Property::query()
                    ->select('owner_person_id')
                    ->whereNotNull('owner_person_id')
                    ->where('captured_by_user_id', $actor->user_id))
                ->orWhereIn('id', Lead::query()
                    ->select('person_id')
                    ->where('assigned_user_id', $actor->user_id));
        });
    }

    public function consents(): HasMany
    {
        return $this->hasMany(PersonConsent::class)->latest('granted_at')->latest('id');
    }

    public function ownedProperties(): HasMany
    {
        return $this->hasMany(Property::class, 'owner_person_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
