<?php

namespace Database\Factories;

use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Location>
 */
class LocationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Larissa',
            'latitude' => 39.639,
            'longitude' => 22.4191,
            'timezone' => 'Europe/Athens',
            'is_active' => true,
        ];
    }
}
