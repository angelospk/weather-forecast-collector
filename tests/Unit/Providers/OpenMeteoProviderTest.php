<?php

namespace Tests\Unit\Providers;

use App\Models\Location;
use App\Weather\Exceptions\ProviderException;
use App\Weather\Providers\OpenMeteoProvider;
use App\Weather\Providers\ProviderRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesProviders;
use Tests\TestCase;

class OpenMeteoProviderTest extends TestCase
{
    use FakesProviders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureProviders();
    }

    private function provider(): OpenMeteoProvider
    {
        return app(ProviderRegistry::class)->active()['open-meteo'];
    }

    private function location(): Location
    {
        return new Location(['name' => 'Larissa', 'latitude' => 39.639, 'longitude' => 22.4191, 'timezone' => 'Europe/Athens']);
    }

    public function test_it_normalises_hourly_and_daily_values(): void
    {
        Http::fake([self::OPEN_METEO_URL => Http::response($this->fixture('open-meteo-forecast'))]);

        $forecast = $this->provider()->fetch($this->location());

        $this->assertCount(48, $forecast->hourly);
        // Unix timestamps are read as UTC: 00:00 in Athens (UTC+2) is 22:00 UTC the day before.
        $this->assertSame('2026-11-19T22:00:00+00:00', $forecast->hourly[0]->validAt->toIso8601String());
        $this->assertSame(10.0, $forecast->hourly[0]->temperatureC);
        $this->assertSame(1.2, $forecast->hourly[5]->precipitationMm);
        $this->assertNull($forecast->hourly[47]->temperatureC, 'a missing value stays null, not 0');

        $this->assertCount(2, $forecast->daily);
        // Daily timestamps are local midnight, so they map to the local date.
        $this->assertSame('2026-11-20', $forecast->daily[0]->validOn);
        $this->assertSame(9.3, $forecast->daily[0]->temperatureMinC);
        $this->assertSame(21.8, $forecast->daily[0]->temperatureMaxC);
        $this->assertSame(1.2, $forecast->daily[0]->precipitationMm);
        $this->assertSame('2026-11-21', $forecast->daily[1]->validOn);
    }

    public function test_it_requests_metric_units_unix_time_and_the_location_timezone(): void
    {
        Http::fake([self::OPEN_METEO_URL => Http::response($this->fixture('open-meteo-forecast'))]);

        $this->provider()->fetch($this->location());

        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://api.open-meteo.com/v1/forecast?')
                && $query['latitude'] === '39.639'
                && $query['timezone'] === 'Europe/Athens'
                && $query['timeformat'] === 'unixtime'
                && $query['hourly'] === 'temperature_2m,precipitation'
                && $query['daily'] === 'temperature_2m_min,temperature_2m_max,precipitation_sum'
                && $query['forecast_days'] === '7';
        });
    }

    public function test_a_client_error_fails_at_once_with_the_provider_reason(): void
    {
        Http::fake([self::OPEN_METEO_URL => Http::response(['error' => true, 'reason' => 'Latitude must be in range of -90 to 90°.'], 400)]);

        try {
            $this->provider()->fetch($this->location());
            $this->fail('Expected a ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('HTTP 400: Latitude must be in range', $e->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_a_server_error_is_retried(): void
    {
        Http::fake([self::OPEN_METEO_URL => Http::sequence()
            ->push('upstream down', 503)
            ->push($this->fixture('open-meteo-forecast')),
        ]);

        $forecast = $this->provider()->fetch($this->location());

        $this->assertCount(48, $forecast->hourly);
        Http::assertSentCount(2);
    }

    public function test_a_rate_limit_that_persists_fails_after_the_configured_retries(): void
    {
        config(['weather.http.retries' => 2]);
        Http::fake([self::OPEN_METEO_URL => Http::response(['error' => true, 'reason' => 'Daily API request limit exceeded.'], 429)]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('HTTP 429');

        try {
            $this->provider()->fetch($this->location());
        } finally {
            Http::assertSentCount(3);
        }
    }

    public function test_a_payload_with_mismatched_columns_is_rejected(): void
    {
        $payload = $this->fixture('open-meteo-forecast');
        array_pop($payload['hourly']['precipitation']);
        Http::fake([self::OPEN_METEO_URL => Http::response($payload)]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage("'hourly.precipitation' is missing or has the wrong length");

        $this->provider()->fetch($this->location());
    }

    public function test_daily_dates_use_the_response_offset_across_a_dst_change(): void
    {
        // Open-Meteo applies one fixed offset (the current one, here summer time
        // +03:00) to the whole response. 26 October is after the change to
        // +02:00, so reading its timestamp with the IANA zone would give 25 October.
        $payload = $this->fixture('open-meteo-forecast');
        $payload['utc_offset_seconds'] = 10800;
        $payload['daily']['time'] = [
            strtotime('2026-10-25 00:00:00 UTC') - 10800,
            strtotime('2026-10-26 00:00:00 UTC') - 10800,
        ];
        Http::fake([self::OPEN_METEO_URL => Http::response($payload)]);

        $forecast = $this->provider()->fetch($this->location());

        $this->assertSame(['2026-10-25', '2026-10-26'], array_map(fn ($d) => $d->validOn, $forecast->daily));
    }

    public function test_a_non_numeric_value_is_rejected_without_echoing_it(): void
    {
        $payload = $this->fixture('open-meteo-forecast');
        $payload['hourly']['temperature_2m'][3] = 'secret-looking-text';
        Http::fake([self::OPEN_METEO_URL => Http::response($payload)]);

        try {
            $this->provider()->fetch($this->location());
            $this->fail('Expected a ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringNotContainsString('secret-looking-text', $e->getMessage());
        }
    }

    public function test_a_payload_without_daily_data_is_rejected(): void
    {
        $payload = $this->fixture('open-meteo-forecast');
        unset($payload['daily']);
        Http::fake([self::OPEN_METEO_URL => Http::response($payload)]);

        $this->expectException(ProviderException::class);

        $this->provider()->fetch($this->location());
    }
}
