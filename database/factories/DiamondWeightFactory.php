<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

final class DiamondWeightFactory extends Factory
{
    public function definition(): array
    {
        return ['carat_hundredths' => fake()->unique()->numberBetween(1, 10000)];
    }
}
