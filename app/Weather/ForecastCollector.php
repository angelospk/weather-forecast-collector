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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches one provider's forecast for one location and stores it as the run
 * for the location's current local day. Safe to call many times a day: a day
 * that already succeeded is skipped, a failed day is retried until the
 * attempt limit is reached.
 */
class ForecastCollector
{
    public const OUTCOME_STORED = 'stored';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_SKIPPED = 'skipped';

    /**
     * Longer than the slowest possible fetch (timeout x attempts, plus delays).
     * The lock expires on its own if the process dies.
     */
    private const LOCK_SECONDS = 300;

    public function __construct(private readonly int $maxAttemptsPerDay) {}

    /**
     * @return array{outcome: string, run: ?ForecastRun}
     */
    public function collect(Location $location, WeatherProvider $provider, bool $force = false): array
    {
        // Two collections of the same pair (e.g. the scheduler and a manual run)
        // must not fetch or write at the same time; the second one skips.
        $lock = Cache::lock("weather:collect:{$location->id}:{$provider->key()}", self::LOCK_SECONDS);
        if (! $lock->get()) {
            return ['outcome' => self::OUTCOME_SKIPPED, 'run' => null];
        }

        try {
            return $this->collectLocked($location, $provider, $force);
        } finally {
            $lock->release();
        }
    }

    private function collectLocked(Location $location, WeatherProvider $provider, bool $force): array
    {
        $now = CarbonImmutable::now();

        $run = ForecastRun::firstOrCreate(
            [
                'location_id' => $location->id,
                'provider' => $provider->key(),
                // A farmer's "day" is local, and so are the daily values.
                'issued_on' => $now->setTimezone($location->timezone)->toDateString(),
            ],
            ['status' => ForecastRun::STATUS_PENDING, 'attempts' => 0],
        );

        if (! $force && ($run->isSucceeded() || $run->attempts >= $this->maxAttemptsPerDay)) {
            return ['outcome' => self::OUTCOME_SKIPPED, 'run' => $run];
        }

        $run->increment('attempts');

        try {
            $this->store($run, $provider->fetch($location), $now);
        } catch (Throwable $e) {
            $this->recordFailure($run, $provider, $e);

            return ['outcome' => self::OUTCOME_FAILED, 'run' => $run];
        }

        return ['outcome' => self::OUTCOME_STORED, 'run' => $run];
    }

    /**
     * Replaces the run's values in one transaction, so a run never holds a
     * mix of two fetches and a failure leaves the previous values in place.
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

    private function recordFailure(ForecastRun $run, WeatherProvider $provider, Throwable $e): void
    {
        // Provider errors are already short and free of secrets. Anything else
        // (e.g. a database error on insert) is logged in full but stored only
        // by type, because the error column is served by the API.
        $error = $e instanceof ProviderException
            ? $e->getMessage()
            : "{$provider->key()}: could not store the forecast (".class_basename($e).')';

        // A failed forced refresh keeps a forecast that already succeeded.
        $run->refresh()->update([
            'status' => $run->isSucceeded() ? ForecastRun::STATUS_SUCCEEDED : ForecastRun::STATUS_FAILED,
            'error' => $error,
        ]);

        Log::warning('Forecast collection failed', [
            'location_id' => $run->location_id,
            'provider' => $provider->key(),
            'attempt' => $run->attempts,
            'error' => $e->getMessage(),
        ]);
    }
}
