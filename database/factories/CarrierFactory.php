<?php

namespace Database\Factories;

use App\Enums\CarrierType;
use App\Models\Carrier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Carrier>
 */
class CarrierFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company(),
            'type' => CarrierType::Container,
            'phone' => fake()->numerify('08##########'),
            'address' => null,
            'province' => null,
            'city' => null,
            'transit_days' => null,
            'notes' => null,
            'is_active' => true,
        ];
    }

    public function byLand(): static
    {
        return $this->state(fn (): array => ['type' => CarrierType::Land]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }
}
