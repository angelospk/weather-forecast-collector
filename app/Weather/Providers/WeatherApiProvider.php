<?php

namespace App\Weather\Providers;

use App\Models\Location;
use App\Weather\Data\DailyValue;
use App\Weather\Data\HourlyValue;
use App\Weather\Data\ProviderForecast;
use App\Weather\Exceptions\ProviderException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * https://www.weatherapi.com/docs/
 *
 * Needs an API key. The response is "nested": one object per day, each with
 * its daily summary and a list of hours. Hours carry a Unix "time_epoch";
 * the day "date" is already the local date of the queried location.
 */
class WeatherApiProvider extends HttpProvider
{
    public function fetch(Location $location): ProviderForecast
    {
        $payload = $this->getJson($this->settings['base_url'].'/forecast.json', [
            'key' => $this->settings['key'],
            'q' => $location->latitude.','.$location->longitude,
            'days' => $this->settings['forecast_days'],
            'aqi' => 'no',
            'alerts' => 'no',
        ]);

        $days = $payload['forecast']['forecastday'] ?? null;
        if (! is_array($days) || $days === []) {
            throw ProviderException::invalidPayload($this->key, "missing or empty 'forecast.forecastday'");
        }

        $hourly = [];
        $daily = [];

        foreach ($days as $day) {
            if (! is_string($day['date'] ?? null) || ! is_array($day['day'] ?? null) || ! is_array($day['hour'] ?? null)) {
                throw ProviderException::invalidPayload($this->key, 'a forecast day lacks date, day or hour');
            }

            $daily[] = new DailyValue(
                validOn: $day['date'],
                temperatureMinC: self::number($day['day']['mintemp_c'] ?? null),
                temperatureMaxC: self::number($day['day']['maxtemp_c'] ?? null),
                precipitationMm: self::number($day['day']['totalprecip_mm'] ?? null),
            );

            foreach ($day['hour'] as $hour) {
                if (! is_int($hour['time_epoch'] ?? null)) {
                    throw ProviderException::invalidPayload($this->key, "an hour lacks 'time_epoch'");
                }

                $hourly[] = new HourlyValue(
                    validAt: CarbonImmutable::createFromTimestampUTC($hour['time_epoch']),
                    temperatureC: self::number($hour['temp_c'] ?? null),
                    precipitationMm: self::number($hour['precip_mm'] ?? null),
                );
            }
        }

        return new ProviderForecast($hourly, $daily, $payload);
    }

    protected function secrets(): array
    {
        return [(string) $this->settings['key']];
    }

    protected function errorReason(Response $response): string
    {
        return (string) ($response->json('error.message') ?? $response->reason());
    }
}
