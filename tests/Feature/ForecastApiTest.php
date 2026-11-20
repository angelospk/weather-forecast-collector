<?php

namespace Tests\Feature;

use App\Models\ForecastRun;
use App\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ForecastApiTest extends TestCase
{
    use RefreshDatabase;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->location = Location::factory()->create();
    }

    /**
     * @param  array<string, array{float, float, float}>  $days  valid_on => [min, max, precip]
     */
    private function makeRun(string $provider, string $issuedOn, array $days, string $status = ForecastRun::STATUS_SUCCEEDED): ForecastRun
    {
        $run = ForecastRun::create([
            'location_id' => $this->location->id,
            'provider' => $provider,
            'issued_on' => $issuedOn,
            'status' => $status,
            'attempts' => 1,
        ]);

        foreach ($days as $validOn => [$min, $max, $precip]) {
            $run->dailyForecasts()->create([
                'valid_on' => $validOn, 'temperature_min_c' => $min,
                'temperature_max_c' => $max, 'precipitation_mm' => $precip,
            ]);
            $run->hourlyForecasts()->create([
                'valid_at' => "{$validOn} 12:00:00+00", 'temperature_c' => $max, 'precipitation_mm' => $precip,
            ]);
        }

        return $run;
    }

    public function test_daily_returns_the_latest_successful_run_of_each_provider(): void
    {
        $this->makeRun('open-meteo', '2026-11-19', ['2026-11-21' => [1, 10, 0]]);
        $this->makeRun('open-meteo', '2026-11-20', ['2026-11-21' => [2, 12, 0.5]]);
        $this->makeRun('open-meteo', '2026-11-21', ['2026-11-21' => [9, 9, 9]], ForecastRun::STATUS_FAILED);
        $this->makeRun('weatherapi', '2026-11-20', ['2026-11-21' => [3, 11, 1.25]]);

        $this->getJson("/api/locations/{$this->location->id}/forecasts/daily")
            ->assertOk()
            ->assertJsonPath('location.timezone', 'Europe/Athens')
            ->assertExactJson([
                'location' => $this->location->only(['id', 'name', 'latitude', 'longitude', 'timezone']),
                'data' => [
                    ['provider' => 'open-meteo', 'issued_on' => '2026-11-20', 'valid_on' => '2026-11-21', 'temperature_min_c' => 2.0, 'temperature_max_c' => 12.0, 'precipitation_mm' => 0.5],
                    ['provider' => 'weatherapi', 'issued_on' => '2026-11-20', 'valid_on' => '2026-11-21', 'temperature_min_c' => 3.0, 'temperature_max_c' => 11.0, 'precipitation_mm' => 1.25],
                ],
            ]);
    }

    public function test_daily_can_read_an_older_run_and_filter_by_provider_and_dates(): void
    {
        $this->makeRun('open-meteo', '2026-11-19', ['2026-11-20' => [0, 8, 0], '2026-11-21' => [1, 10, 0]]);
        $this->makeRun('open-meteo', '2026-11-20', ['2026-11-21' => [2, 12, 0.5]]);
        $this->makeRun('weatherapi', '2026-11-19', ['2026-11-21' => [3, 11, 1]]);

        $this->getJson("/api/locations/{$this->location->id}/forecasts/daily?issued_on=2026-11-19&provider=open-meteo&from=2026-11-21")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.issued_on', '2026-11-19')
            ->assertJsonPath('data.0.temperature_max_c', 10);
    }

    public function test_hourly_returns_utc_times_and_filters_by_time(): void
    {
        $this->makeRun('open-meteo', '2026-11-20', ['2026-11-20' => [0, 8, 0], '2026-11-21' => [1, 10, 0]]);

        $this->getJson("/api/locations/{$this->location->id}/forecasts/hourly?from=2026-11-21T00:00:00Z")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.valid_at', '2026-11-21T12:00:00Z')
            ->assertJsonPath('data.0.temperature_c', 10);
    }

    public function test_history_shows_every_forecast_made_for_a_day_with_lead_time(): void
    {
        $this->makeRun('open-meteo', '2026-11-18', ['2026-11-21' => [1, 15, 4]]);
        $this->makeRun('open-meteo', '2026-11-20', ['2026-11-21' => [2, 12, 0.5]]);
        $this->makeRun('weatherapi', '2026-11-19', ['2026-11-21' => [3, 11, 1]]);

        $response = $this->getJson("/api/locations/{$this->location->id}/forecasts/daily/2026-11-21/history")
            ->assertOk()
            ->assertJsonPath('valid_on', '2026-11-21');

        $this->assertSame([3, 1], array_column($response->json('data.open-meteo'), 'lead_days'));
        $this->assertSame([15, 12], array_column($response->json('data.open-meteo'), 'temperature_max_c'));
        $this->assertSame([2], array_column($response->json('data.weatherapi'), 'lead_days'));
    }

    public function test_runs_lists_the_collection_log_with_errors(): void
    {
        $this->makeRun('open-meteo', '2026-11-20', []);
        ForecastRun::create([
            'location_id' => $this->location->id, 'provider' => 'weatherapi', 'issued_on' => '2026-11-20',
            'status' => ForecastRun::STATUS_FAILED, 'attempts' => 3, 'error' => 'weatherapi: HTTP 503',
        ]);

        $this->getJson("/api/locations/{$this->location->id}/runs?status=failed")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.error', 'weatherapi: HTTP 503')
            ->assertJsonMissingPath('data.0.raw_response');
    }

    public function test_invalid_parameters_get_a_422_and_unknown_locations_a_404(): void
    {
        $this->getJson("/api/locations/{$this->location->id}/forecasts/daily?provider=nope")
            ->assertUnprocessable()->assertJsonValidationErrors('provider');
        $this->getJson("/api/locations/{$this->location->id}/forecasts/daily?from=2026-11-22&to=2026-11-21")
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson("/api/locations/{$this->location->id}/forecasts/daily/21-11-2026/history")
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->getJson('/api/locations/999/forecasts/daily')->assertNotFound();
        $this->getJson('/api/locations/abc/forecasts/daily')->assertNotFound();
        $this->getJson('/api/locations/99999999999999999999/runs')->assertNotFound();
    }

    public function test_locations_are_listed(): void
    {
        $this->getJson('/api/locations')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Larissa')
            ->assertJsonPath('data.0.timezone', 'Europe/Athens');
    }
}
