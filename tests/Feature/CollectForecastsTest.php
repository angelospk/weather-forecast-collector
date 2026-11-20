<?php

namespace Tests\Feature;

use App\Models\DailyForecast;
use App\Models\ForecastRun;
use App\Models\HourlyForecast;
use App\Models\Location;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesProviders;
use Tests\TestCase;

class CollectForecastsTest extends TestCase
{
    use FakesProviders;
    use RefreshDatabase;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureProviders();
        $this->location = Location::factory()->create();
        CarbonImmutable::setTestNow('2026-11-20 06:00:00 UTC');
    }

    public function test_it_stores_a_run_with_hourly_and_daily_values_per_provider(): void
    {
        $this->fakeBothProvidersOk();

        $this->artisan('weather:collect')->assertSuccessful();

        $runs = ForecastRun::orderBy('provider')->get();
        $this->assertSame(['open-meteo', 'weatherapi'], $runs->pluck('provider')->all());
        foreach ($runs as $run) {
            $this->assertSame(ForecastRun::STATUS_SUCCEEDED, $run->status);
            $this->assertSame('2026-11-20', $run->issued_on->toDateString());
            $this->assertSame(1, $run->attempts);
            $this->assertNotNull($run->raw_response);
            $this->assertSame(48, $run->hourlyForecasts()->count());
            $this->assertSame(2, $run->dailyForecasts()->count());
        }

        $daily = DailyForecast::whereBelongsTo($runs[0])->where('valid_on', '2026-11-20')->sole();
        $this->assertSame(9.3, $daily->temperature_min_c);
        $this->assertSame(21.8, $daily->temperature_max_c);
    }

    public function test_a_second_run_on_the_same_day_does_not_call_the_providers(): void
    {
        $this->fakeBothProvidersOk();
        $this->artisan('weather:collect')->assertSuccessful();

        CarbonImmutable::setTestNow('2026-11-20 07:00:00 UTC');
        $this->artisan('weather:collect')->assertSuccessful();

        Http::assertSentCount(2);
        $this->assertSame(2, ForecastRun::count());
    }

    public function test_one_failing_provider_does_not_stop_the_other(): void
    {
        Http::fake([
            self::OPEN_METEO_URL => Http::response('down', 503),
            self::WEATHERAPI_URL => Http::response($this->fixture('weatherapi-forecast')),
        ]);

        $this->artisan('weather:collect')->assertFailed();

        $failed = ForecastRun::where('provider', 'open-meteo')->sole();
        $this->assertSame(ForecastRun::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('HTTP 503', $failed->error);
        $this->assertSame(0, $failed->hourlyForecasts()->count());

        $this->assertSame(ForecastRun::STATUS_SUCCEEDED, ForecastRun::where('provider', 'weatherapi')->sole()->status);
    }

    public function test_a_failed_day_is_retried_on_the_next_run_and_then_succeeds(): void
    {
        Http::fake([
            self::OPEN_METEO_URL => Http::sequence()
                ->push('down', 503)->push('down', 503)->push('down', 503)
                ->push($this->fixture('open-meteo-forecast')),
        ]);

        $this->artisan('weather:collect', ['--provider' => ['open-meteo']])->assertFailed();
        CarbonImmutable::setTestNow('2026-11-20 07:00:00 UTC');
        $this->artisan('weather:collect', ['--provider' => ['open-meteo']])->assertSuccessful();

        $run = ForecastRun::sole();
        $this->assertSame(ForecastRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame(2, $run->attempts);
        $this->assertNull($run->error);
    }

    public function test_it_stops_retrying_after_the_daily_attempt_limit(): void
    {
        config(['weather.collection.max_attempts_per_day' => 2, 'weather.http.retries' => 0]);
        Http::fake([self::OPEN_METEO_URL => Http::response('down', 503)]);

        foreach (range(1, 4) as $hour) {
            $this->artisan('weather:collect', ['--provider' => ['open-meteo']]);
        }

        Http::assertSentCount(2);
        $this->assertSame(2, ForecastRun::sole()->attempts);
    }

    public function test_force_replaces_the_days_values_without_duplicates(): void
    {
        $updated = $this->fixture('open-meteo-forecast');
        $updated['daily']['temperature_2m_max'][0] = 30.5;
        Http::fake([
            self::OPEN_METEO_URL => Http::sequence()
                ->push($this->fixture('open-meteo-forecast'))
                ->push($updated),
            self::WEATHERAPI_URL => Http::response($this->fixture('weatherapi-forecast')),
        ]);

        $this->artisan('weather:collect')->assertSuccessful();
        $this->artisan('weather:collect', ['--force' => true])->assertSuccessful();

        Http::assertSentCount(4);
        $this->assertSame(2, ForecastRun::count());
        $this->assertSame(96, HourlyForecast::count());
        $this->assertSame(4, DailyForecast::count());
        $this->assertSame(30.5, DailyForecast::where('valid_on', '2026-11-20')
            ->whereRelation('forecastRun', 'provider', 'open-meteo')->sole()->temperature_max_c);
    }

    public function test_a_failed_forced_refetch_keeps_the_successful_forecast(): void
    {
        Http::fake([self::OPEN_METEO_URL => Http::sequence()
            ->push($this->fixture('open-meteo-forecast'))
            ->push('down', 503)->push('down', 503)->push('down', 503),
        ]);

        $this->artisan('weather:collect', ['--provider' => ['open-meteo']])->assertSuccessful();
        $this->artisan('weather:collect', ['--provider' => ['open-meteo'], '--force' => true])->assertFailed();

        $run = ForecastRun::sole();
        $this->assertSame(ForecastRun::STATUS_SUCCEEDED, $run->status);
        $this->assertStringContainsString('HTTP 503', $run->error);
        $this->assertSame(48, $run->hourlyForecasts()->count());
    }

    public function test_a_payload_that_cannot_be_stored_fails_only_its_own_run(): void
    {
        $duplicateHours = $this->fixture('open-meteo-forecast');
        $duplicateHours['hourly']['time'][1] = $duplicateHours['hourly']['time'][0];
        Http::fake([
            self::OPEN_METEO_URL => Http::response($duplicateHours),
            self::WEATHERAPI_URL => Http::response($this->fixture('weatherapi-forecast')),
        ]);

        $this->artisan('weather:collect')->assertFailed();

        $failed = ForecastRun::where('provider', 'open-meteo')->sole();
        $this->assertSame(ForecastRun::STATUS_FAILED, $failed->status);
        $this->assertSame(0, $failed->hourlyForecasts()->count());
        $this->assertSame(ForecastRun::STATUS_SUCCEEDED, ForecastRun::where('provider', 'weatherapi')->sole()->status);
    }

    public function test_the_day_of_a_run_is_the_local_day_of_the_location(): void
    {
        // 23:30 UTC on the 20th is 01:30 on the 21st in Athens.
        CarbonImmutable::setTestNow('2026-11-20 23:30:00 UTC');
        $this->fakeBothProvidersOk();

        $this->artisan('weather:collect')->assertSuccessful();

        $this->assertSame(['2026-11-21'], ForecastRun::get()->map(fn ($r) => $r->issued_on->toDateString())->unique()->values()->all());
    }

    public function test_a_pair_that_is_being_collected_elsewhere_is_skipped(): void
    {
        $this->fakeBothProvidersOk();
        $lock = Cache::lock("weather:collect:{$this->location->id}:open-meteo", 60);
        $lock->get();

        $this->artisan('weather:collect')->assertSuccessful();

        $lock->release();
        $this->assertSame(['weatherapi'], ForecastRun::pluck('provider')->all());
    }

    public function test_a_new_day_keeps_the_previous_forecast(): void
    {
        $this->fakeBothProvidersOk();

        $this->artisan('weather:collect')->assertSuccessful();
        CarbonImmutable::setTestNow('2026-11-21 06:00:00 UTC');
        $this->artisan('weather:collect')->assertSuccessful();

        $this->assertSame(
            ['2026-11-20', '2026-11-21'],
            ForecastRun::where('provider', 'open-meteo')->orderBy('issued_on')->get()
                ->map(fn (ForecastRun $r) => $r->issued_on->toDateString())->all(),
        );
    }

    public function test_a_provider_without_a_key_is_skipped_with_a_warning(): void
    {
        config(['weather.providers.weatherapi.key' => null]);
        $this->fakeBothProvidersOk();

        $this->artisan('weather:collect')
            ->expectsOutputToContain('Skipping provider weatherapi: missing setting(s): key')
            ->assertSuccessful();

        $this->assertSame(['open-meteo'], ForecastRun::pluck('provider')->all());
    }

    public function test_inactive_locations_are_not_collected(): void
    {
        $this->location->update(['is_active' => false]);
        $this->fakeBothProvidersOk();

        $this->artisan('weather:collect')->assertFailed();

        Http::assertNothingSent();
    }
}
