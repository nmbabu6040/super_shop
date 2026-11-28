<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Development and test data only.
 *
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    protected $model = Supplier::class;

    public function definition(): array
    {
        return [
            'code' => 'SUP-' . fake()->unique()->numerify('######'),
            'name' => fake()->unique()->company(),
            'contact_person' => fake()->name(),
            'phone' => '01' . fake()->numerify('#########'),
            'email' => fake()->unique()->safeEmail(),
            'address' => fake()->streetAddress(),
            'city' => fake()->city(),
            'payment_terms_days' => 0,
            'is_active' => true,
        ];
    }
}
