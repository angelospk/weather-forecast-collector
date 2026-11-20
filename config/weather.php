<?php

use App\Weather\Providers\OpenMeteoProvider;
use App\Weather\Providers\WeatherApiProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Weather providers
    |--------------------------------------------------------------------------
    |
    | Each entry is one forecast source. The array key is the provider key that
    | is stored with every forecast run and used in the API (?provider=...).
    | "required" lists the settings that must be filled in; a provider with an
    | empty required setting is skipped with a warning instead of failing.
    |
    */

    'providers' => [

        'open-meteo' => [
            'class' => OpenMeteoProvider::class,
            'enabled' => (bool) env('OPEN_METEO_ENABLED', true),
            'base_url' => env('OPEN_METEO_BASE_URL', 'https://api.open-meteo.com/v1'),
            'forecast_days' => (int) env('OPEN_METEO_FORECAST_DAYS', 7),
            'required' => [],
        ],

        'weatherapi' => [
            'class' => WeatherApiProvider::class,
            'enabled' => (bool) env('WEATHERAPI_ENABLED', true),
            'base_url' => env('WEATHERAPI_BASE_URL', 'https://api.weatherapi.com/v1'),
            'key' => env('WEATHERAPI_KEY'),
            // The free plan returns at most 3 forecast days.
            'forecast_days' => (int) env('WEATHERAPI_FORECAST_DAYS', 3),
            'required' => ['key'],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP behaviour
    |--------------------------------------------------------------------------
    |
    | Retries happen inside one collection attempt and only for transient
    | errors (connection problems, HTTP 429 and 5xx).
    |
    */

    'http' => [
        'timeout' => (int) env('WEATHER_HTTP_TIMEOUT', 10),
        'retries' => (int) env('WEATHER_HTTP_RETRIES', 2),
        'retry_delay_ms' => (int) env('WEATHER_HTTP_RETRY_DELAY_MS', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Collection
    |--------------------------------------------------------------------------
    |
    | The scheduler runs the collector every hour. A location/provider pair is
    | fetched only while it has no successful run for its current local day, so
    | a provider is called once per day and a failed fetch is retried in the
    | next hour, up to max_attempts_per_day times.
    |
    */

    'collection' => [
        'max_attempts_per_day' => (int) env('WEATHER_MAX_ATTEMPTS_PER_DAY', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default location
    |--------------------------------------------------------------------------
    |
    | Seeded on first start. Larissa sits in the middle of the Thessaly plain,
    | the largest farming area in Greece.
    |
    */

    'default_location' => [
        'name' => env('WEATHER_LOCATION_NAME', 'Larissa'),
        'latitude' => (float) env('WEATHER_LOCATION_LAT', 39.6390),
        'longitude' => (float) env('WEATHER_LOCATION_LON', 22.4191),
        'timezone' => env('WEATHER_LOCATION_TZ', 'Europe/Athens'),
    ],

];
