<?php

namespace Database\Factories;

use App\Models\Person;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Use sempre dentro de CurrentTenant::runAs: o tenant_id vem do contexto.
 *
 * @extends Factory<Person>
 */
class PersonFactory extends Factory
{
    protected $model = Person::class;

    public function definition(): array
    {
        return [
            'kind' => ['owner'],
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+5511'.fake()->unique()->numerify('9########'),
        ];
    }
}
