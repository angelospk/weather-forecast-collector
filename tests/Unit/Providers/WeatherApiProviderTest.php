<?php

namespace Tests\Unit\Providers;

use App\Models\Location;
use App\Weather\Exceptions\ProviderException;
use App\Weather\Providers\ProviderRegistry;
use App\Weather\Providers\WeatherApiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesProviders;
use Tests\TestCase;

class WeatherApiProviderTest extends TestCase
{
    use FakesProviders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureProviders();
    }

    private function provider(): WeatherApiProvider
    {
        return app(ProviderRegistry::class)->active()['weatherapi'];
    }

    private function location(): Location
    {
        return new Location(['name' => 'Larissa', 'latitude' => 39.639, 'longitude' => 22.4191, 'timezone' => 'Europe/Athens']);
    }

    public function test_it_normalises_hourly_and_daily_values(): void
    {
        Http::fake([self::WEATHERAPI_URL => Http::response($this->fixture('weatherapi-forecast'))]);

        $forecast = $this->provider()->fetch($this->location());

        $this->assertCount(48, $forecast->hourly);
        $this->assertSame('2026-11-19T22:00:00+00:00', $forecast->hourly[0]->validAt->toIso8601String());
        $this->assertSame(9.5, $forecast->hourly[0]->temperatureC);
        $this->assertSame(0.4, $forecast->hourly[6]->precipitationMm);

        $this->assertCount(2, $forecast->daily);
        $this->assertSame('2026-11-20', $forecast->daily[0]->validOn);
        $this->assertSame(9.8, $forecast->daily[0]->temperatureMinC);
        $this->assertSame(22.1, $forecast->daily[0]->temperatureMaxC);
        $this->assertSame(0.4, $forecast->daily[0]->precipitationMm);
    }

    public function test_it_queries_by_coordinates_within_the_free_plan_limit(): void
    {
        Http::fake([self::WEATHERAPI_URL => Http::response($this->fixture('weatherapi-forecast'))]);

        $this->provider()->fetch($this->location());

        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['q'] === '39.639,22.4191' && $query['days'] === '3' && $query['key'] === 'test-secret-key';
        });
    }

    public function test_a_rejected_key_fails_at_once_and_the_key_never_reaches_the_message(): void
    {
        Http::fake([self::WEATHERAPI_URL => Http::response(
            ['error' => ['code' => 2008, 'message' => 'API key test-secret-key has been disabled.']], 403,
        )]);

        try {
            $this->provider()->fetch($this->location());
            $this->fail('Expected a ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('HTTP 403: API key [redacted] has been disabled.', $e->getMessage());
            $this->assertStringNotContainsString('test-secret-key', $e->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_a_connection_error_is_retried_then_reported_without_the_key(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            throw new ConnectionException(
                'cURL error 28: timed out for https://api.weatherapi.com/v1/forecast.json?key=test-secret-key&q=1,2'
            );
        });

        try {
            $this->provider()->fetch($this->location());
            $this->fail('Expected a ProviderException');
        } catch (ProviderException $e) {
            $this->assertStringContainsString('connection failed', $e->getMessage());
            $this->assertStringNotContainsString('test-secret-key', $e->getMessage());
        }

        $this->assertSame(3, $calls, 'one request plus two retries');
    }

    public function test_a_payload_without_forecast_days_is_rejected(): void
    {
        Http::fake([self::WEATHERAPI_URL => Http::response(['location' => ['tz_id' => 'Europe/Athens'], 'current' => []])]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage("missing or empty 'forecast.forecastday'");

        $this->provider()->fetch($this->location());
    }

    public function test_a_different_timezone_at_the_matched_location_is_rejected(): void
    {
        $payload = $this->fixture('weatherapi-forecast');
        $payload['location']['tz_id'] = 'Europe/Sofia';
        Http::fake([self::WEATHERAPI_URL => Http::response($payload)]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage("timezone 'Europe/Sofia' differs from the location timezone 'Europe/Athens'");

        $this->provider()->fetch($this->location());
    }

    public static function brokenDays(): array
    {
        return [
            'day without hours' => ['hour', []],
            'date not in Y-m-d' => ['date', '20-11-2026'],
        ];
    }

    #[DataProvider('brokenDays')]
    public function test_a_broken_forecast_day_is_rejected(string $field, mixed $value): void
    {
        $payload = $this->fixture('weatherapi-forecast');
        $payload['forecast']['forecastday'][1][$field] = $value;
        Http::fake([self::WEATHERAPI_URL => Http::response($payload)]);

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('a forecast day lacks a Y-m-d date, a day summary or hours');

        $this->provider()->fetch($this->location());
    }

    public function test_a_provider_without_a_key_is_not_active(): void
    {
        config(['weather.providers.weatherapi.key' => '']);
        $registry = app(ProviderRegistry::class);

        $this->assertArrayNotHasKey('weatherapi', $registry->active());
        $this->assertSame(['weatherapi' => 'missing setting(s): key'], $registry->misconfigured());
    }
}
