<?php

namespace Database\Seeders;

use App\Models\Location;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Creates the default location from config/weather.php. Safe to run on
     * every start: it never creates a second copy.
     */
    public function run(): void
    {
        $default = config('weather.default_location');

        Location::firstOrCreate(
            // Rounded like the decimal(8,5) columns, so a restart finds the same row.
            ['latitude' => round($default['latitude'], 5), 'longitude' => round($default['longitude'], 5)],
            ['name' => $default['name'], 'timezone' => $default['timezone']],
        );
    }
}
