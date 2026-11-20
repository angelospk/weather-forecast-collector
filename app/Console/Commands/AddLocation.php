<?php

namespace App\Console\Commands;

use App\Models\Location;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class AddLocation extends Command
{
    protected $signature = 'weather:location:add
        {name : Display name}
        {latitude : Decimal degrees, -90..90}
        {longitude : Decimal degrees, -180..180}
        {timezone : IANA timezone, e.g. Europe/Athens}';

    protected $description = 'Add a location to collect forecasts for';

    public function handle(): int
    {
        $validator = Validator::make($this->arguments(), [
            'name' => ['required', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'timezone' => ['required', 'in:'.implode(',', DateTimeZone::listIdentifiers())],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::INVALID;
        }

        $location = Location::updateOrCreate(
            ['latitude' => round((float) $this->argument('latitude'), 5), 'longitude' => round((float) $this->argument('longitude'), 5)],
            ['name' => $this->argument('name'), 'timezone' => $this->argument('timezone'), 'is_active' => true],
        );

        $this->info("Location #{$location->id} {$location->name} is active.");

        return self::SUCCESS;
    }
}
