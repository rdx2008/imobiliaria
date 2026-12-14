<?php

namespace Database\Factories;

use App\Enums\PropertyPurpose;
use App\Models\Property;
use App\Models\PropertyType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Use sempre dentro de CurrentTenant::runAs: o tenant_id vem do contexto.
 *
 * @extends Factory<Property>
 */
class PropertyFactory extends Factory
{
    protected $model = Property::class;

    public function definition(): array
    {
        return [
            'title' => 'Apartamento '.fake()->numberBetween(1, 4).' quartos em '.fake()->city(),
            'purpose' => PropertyPurpose::Sale,
            'type_id' => PropertyType::where('code', 'apartamento')->value('id'),
            'sale_price_cents' => fake()->numberBetween(200_000, 2_000_000) * 100,
            'bedrooms' => 3,
            'bathrooms' => 2,
            'parking' => 1,
            'area_useful' => 85,
            'address' => ['neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP'],
            'show_address_level' => 'neighborhood',
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Property $property): void {
            $property->code ??= 'AP'.fake()->unique()->numerify('####');
            $property->slug ??= Str::slug($property->title).'-'.Str::lower($property->code);
        });
    }
}
