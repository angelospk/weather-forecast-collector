<?php

namespace App\Weather\Providers;

use App\Models\Location;
use App\Weather\Data\ProviderForecast;
use App\Weather\Exceptions\ProviderException;

/**
 * A forecast source. Implementations translate one provider's API into the
 * common, normalised shape. They do not touch the database.
 */
interface WeatherProvider
{
    /**
     * Stable identifier stored with every run, e.g. "open-meteo".
     */
    public function key(): string;

    /**
     * @throws ProviderException when no usable forecast can be fetched.
     */
    public function fetch(Location $location): ProviderForecast;
}
