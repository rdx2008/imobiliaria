<?php

namespace App\Actions;

use App\Models\Property;
use App\Models\PropertyPriceHistory;
use App\Models\PropertyType;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cria e altera imóveis. Recebe dados JÁ validados e separados:
 * - $data: só campos do $fillable.
 * - $privileged: captador, comissão e destaque. O controller só repassa quando a
 *   policy managePrivileged permite; aqui revalidamos o papel por segurança.
 * - $ownerPersonId: já conferido contra as pessoas visíveis ao usuário.
 */
class SaveProperty
{
    private const PRICE_FIELDS = ['sale' => 'sale_price_cents', 'rent' => 'rent_price_cents'];

    public function __construct(private CurrentTenant $context) {}

    public function create(array $data, array $privileged, ?int $ownerPersonId, TenantUser $actor): Property
    {
        return DB::transaction(function () use ($data, $privileged, $ownerPersonId, $actor) {
            // Lock na linha do tenant: dois cadastros simultâneos não geram o mesmo código.
            $tenant = Tenant::whereKey($this->context->id())->lockForUpdate()->firstOrFail();
            $tenant->increment('property_seq');

            $type = PropertyType::findOrFail($data['type_id']);

            $property = new Property($data);
            $property->code = $type->prefix.str_pad((string) $tenant->property_seq, 4, '0', STR_PAD_LEFT);
            $property->slug = Str::slug(Str::limit($data['title'], 120, '')).'-'.Str::lower($property->code);
            $property->owner_person_id = $ownerPersonId;
            $property->captured_by_user_id = $actor->user_id;
            $this->applyPrivileged($property, $privileged, $actor);
            $property->save();

            foreach (self::PRICE_FIELDS as $field => $column) {
                if ($property->{$column} !== null) {
                    $this->recordPrice($property, $field, null, $property->{$column}, $actor, 'Cadastro');
                }
            }

            return $property;
        });
    }

    public function update(Property $property, array $data, array $privileged, ?int $ownerPersonId, TenantUser $actor, ?string $reason): Property
    {
        return DB::transaction(function () use ($property, $data, $privileged, $ownerPersonId, $actor, $reason) {
            $locked = Property::whereKey($property->getKey())->lockForUpdate()->firstOrFail();

            $before = array_map(fn ($column) => $locked->{$column}, self::PRICE_FIELDS);

            $locked->fill($data);
            $locked->owner_person_id = $ownerPersonId;
            $this->applyPrivileged($locked, $privileged, $actor);
            $locked->save();

            foreach (self::PRICE_FIELDS as $field => $column) {
                if ($before[$field] !== $locked->{$column}) {
                    $this->recordPrice($locked, $field, $before[$field], $locked->{$column}, $actor, $reason);
                }
            }

            return $locked;
        });
    }

    private function applyPrivileged(Property $property, array $privileged, TenantUser $actor): void
    {
        if (! $actor->hasRole(\App\Enums\Role::Owner, \App\Enums\Role::Manager)) {
            return;
        }

        foreach (['captured_by_user_id', 'commission_percent', 'highlight'] as $field) {
            if (array_key_exists($field, $privileged)) {
                $property->{$field} = $privileged[$field];
            }
        }
    }

    private function recordPrice(Property $property, string $field, ?int $old, ?int $new, TenantUser $actor, ?string $reason): void
    {
        $entry = new PropertyPriceHistory;
        $entry->property_id = $property->id;
        $entry->field = $field;
        $entry->old_cents = $old;
        $entry->new_cents = $new;
        $entry->changed_by = $actor->user_id;
        $entry->reason = $reason;
        $entry->save();
    }
}
