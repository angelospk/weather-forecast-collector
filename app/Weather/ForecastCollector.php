<?php

namespace App\Weather;

use App\Models\ForecastRun;
use App\Models\Location;
use App\Weather\Data\DailyValue;
use App\Weather\Data\HourlyValue;
use App\Weather\Data\ProviderForecast;
use App\Weather\Exceptions\ProviderException;
use App\Weather\Providers\WeatherProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fetches one provider's forecast for one location and stores it as the
 * run for the current UTC day. Safe to call many times a day: a day that
 * already succeeded is skipped, a failed day is retried until the attempt
 * limit is reached.
 */
class ForecastCollector
{
    public const OUTCOME_STORED = 'stored';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_SKIPPED = 'skipped';

    public function __construct(private readonly int $maxAttemptsPerDay) {}

    /**
     * @return array{outcome: string, run: ForecastRun}
     */
    public function collect(Location $location, WeatherProvider $provider, CarbonImmutable $now, bool $force = false): array
    {
        $run = ForecastRun::firstOrCreate(
            [
                'location_id' => $location->id,
                'provider' => $provider->key(),
                'issued_on' => $now->utc()->toDateString(),
            ],
            ['status' => ForecastRun::STATUS_PENDING, 'attempts' => 0],
        );

        if (! $force && ($run->succeeded() || $run->attempts >= $this->maxAttemptsPerDay)) {
            return ['outcome' => self::OUTCOME_SKIPPED, 'run' => $run];
        }

        $run->increment('attempts');

        try {
            $forecast = $provider->fetch($location);
        } catch (ProviderException $e) {
            $run->update(['status' => ForecastRun::STATUS_FAILED, 'error' => $e->getMessage()]);
            Log::warning('Forecast fetch failed', [
                'location_id' => $location->id,
                'provider' => $provider->key(),
                'attempt' => $run->attempts,
                'error' => $e->getMessage(),
            ]);

            return ['outcome' => self::OUTCOME_FAILED, 'run' => $run];
        }

        $this->store($run, $forecast, $now);

        return ['outcome' => self::OUTCOME_STORED, 'run' => $run];
    }

    /**
     * Replaces the run's values in one transaction, so a run never holds a
     * mix of two fetches and a crash leaves the previous values in place.
     */
    private function store(ForecastRun $run, ProviderForecast $forecast, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($run, $forecast, $now) {
            $run->hourlyForecasts()->delete();
            $run->dailyForecasts()->delete();

            $hourly = array_map(fn (HourlyValue $v) => [
                'forecast_run_id' => $run->id,
                'valid_at' => $v->validAt->utc(),
                'temperature_c' => $v->temperatureC,
                'precipitation_mm' => $v->precipitationMm,
            ], $forecast->hourly);

            $daily = array_map(fn (DailyValue $v) => [
                'forecast_run_id' => $run->id,
                'valid_on' => $v->validOn,
                'temperature_min_c' => $v->temperatureMinC,
                'temperature_max_c' => $v->temperatureMaxC,
                'precipitation_mm' => $v->precipitationMm,
            ], $forecast->daily);

            foreach (array_chunk($hourly, 500) as $chunk) {
                $run->hourlyForecasts()->insert($chunk);
            }
            foreach (array_chunk($daily, 500) as $chunk) {
                $run->dailyForecasts()->insert($chunk);
            }

            $run->update([
                'status' => ForecastRun::STATUS_SUCCEEDED,
                'fetched_at' => $now,
                'error' => null,
                'raw_response' => $forecast->rawPayload,
            ]);
        });
    }
}
