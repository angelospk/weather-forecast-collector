<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Http;

trait FakesProviders
{
    protected const OPEN_METEO_URL = 'api.open-meteo.com/*';

    protected const WEATHERAPI_URL = 'api.weatherapi.com/*';

    protected function configureProviders(): void
    {
        config([
            'weather.providers.weatherapi.key' => 'test-secret-key',
            'weather.http.retry_delay_ms' => 0,
        ]);
    }

    protected function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/{$name}.json")), true);
    }

    protected function fakeBothProvidersOk(): void
    {
        Http::fake([
            self::OPEN_METEO_URL => Http::response($this->fixture('open-meteo-forecast')),
            self::WEATHERAPI_URL => Http::response($this->fixture('weatherapi-forecast')),
        ]);
    }
}
