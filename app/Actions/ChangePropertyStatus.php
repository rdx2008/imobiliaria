<?php

namespace App\Actions;

use App\Enums\PropertyStatus;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aplica uma transição da máquina de estados, com lock para que duas
 * pessoas não reservem ou vendam o mesmo imóvel ao mesmo tempo.
 */
class ChangePropertyStatus
{
    public function handle(Property $property, string $action): Property
    {
        $transition = PropertyStatus::transitions()[$action] ?? null;

        if (! $transition) {
            throw ValidationException::withMessages(['status' => 'Ação inválida.']);
        }

        return DB::transaction(function () use ($property, $action, $transition) {
            $locked = Property::whereKey($property->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, $transition['from'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Não é possível "'.$transition['label'].'" um imóvel '.mb_strtolower($locked->status->label()).'.',
                ]);
            }

            if ($action === 'publish') {
                $this->assertPublishable($locked);
            }

            $locked->status = $transition['to'];
            $locked->status_changed_at = now();
            $locked->save();

            return $locked;
        });
    }

    private function assertPublishable(Property $property): void
    {
        $errors = [];

        if ($property->purpose->forSale() && ! $property->sale_price_cents) {
            $errors[] = 'informe o preço de venda';
        }

        if ($property->purpose->forRent() && ! $property->rent_price_cents) {
            $errors[] = 'informe o valor do aluguel';
        }

        if (empty($property->address['city']) || empty($property->address['neighborhood'])) {
            $errors[] = 'informe bairro e cidade';
        }

        if ($errors) {
            throw ValidationException::withMessages(['status' => 'Para publicar, '.implode(', ', $errors).'.']);
        }
    }
}
