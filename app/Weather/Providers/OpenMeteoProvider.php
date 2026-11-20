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
 * https://open-meteo.com/en/docs
 *
 * No API key. The response is "columnar": one array of times plus one array
 * per variable. We ask for Unix timestamps so hourly times are unambiguous,
 * and pass the location timezone so the daily aggregates cover local days.
 *
 * Known limit: for zones with a 30/45-minute offset (e.g. Asia/Kolkata) the
 * hourly series is aligned to local hours, not to UTC hours.
 */
class OpenMeteoProvider extends HttpProvider
{
    private const HOURLY = ['temperature_2m', 'precipitation'];

    private const DAILY = ['temperature_2m_min', 'temperature_2m_max', 'precipitation_sum'];

    public function fetch(Location $location): ProviderForecast
    {
        $payload = $this->getJson($this->settings['base_url'].'/forecast', [
            'latitude' => $location->latitude,
            'longitude' => $location->longitude,
            'hourly' => implode(',', self::HOURLY),
            'daily' => implode(',', self::DAILY),
            'timezone' => $location->timezone,
            'timeformat' => 'unixtime',
            'temperature_unit' => 'celsius',
            'precipitation_unit' => 'mm',
            'forecast_days' => $this->settings['forecast_days'],
        ]);

        $hourly = $this->columns($payload, 'hourly', self::HOURLY);
        $daily = $this->columns($payload, 'daily', self::DAILY);

        // Open-Meteo shifts every timestamp by one fixed offset, the one in
        // force at request time. Adding it back gives the local date even when
        // a DST change falls inside the forecast range.
        $offset = $payload['utc_offset_seconds'] ?? null;
        if (! is_int($offset)) {
            throw ProviderException::invalidPayload($this->key, "missing 'utc_offset_seconds'");
        }

        return new ProviderForecast(
            hourly: array_map(fn (int $i) => new HourlyValue(
                validAt: CarbonImmutable::createFromTimestampUTC($hourly['time'][$i]),
                temperatureC: self::number($hourly['temperature_2m'][$i]),
                precipitationMm: self::number($hourly['precipitation'][$i]),
            ), array_keys($hourly['time'])),
            daily: array_map(fn (int $i) => new DailyValue(
                validOn: CarbonImmutable::createFromTimestampUTC($daily['time'][$i] + $offset)->toDateString(),
                temperatureMinC: self::number($daily['temperature_2m_min'][$i]),
                temperatureMaxC: self::number($daily['temperature_2m_max'][$i]),
                precipitationMm: self::number($daily['precipitation_sum'][$i]),
            ), array_keys($daily['time'])),
            rawPayload: $payload,
        );
    }

    protected function errorReason(Response $response): string
    {
        return (string) ($response->json('reason') ?? $response->reason());
    }

    /**
     * Checks that a block has a time array and one same-length array per variable.
     */
    private function columns(array $payload, string $block, array $variables): array
    {
        $columns = $payload[$block] ?? null;

        if (! is_array($columns) || ! is_array($columns['time'] ?? null) || $columns['time'] === [] || ! array_is_list($columns['time'])) {
            throw ProviderException::invalidPayload($this->key, "missing or empty '{$block}.time'");
        }

        $count = count($columns['time']);
        foreach ($variables as $variable) {
            if (! is_array($columns[$variable] ?? null) || ! array_is_list($columns[$variable]) || count($columns[$variable]) !== $count) {
                throw ProviderException::invalidPayload($this->key, "'{$block}.{$variable}' is missing or has the wrong length");
            }
        }

        foreach ($columns['time'] as $time) {
            if (! is_int($time)) {
                throw ProviderException::invalidPayload($this->key, "'{$block}.time' must contain Unix timestamps");
            }
        }

        return $columns;
    }
}
