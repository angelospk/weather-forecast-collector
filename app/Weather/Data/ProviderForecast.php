<?php

namespace App\Weather\Data;

/**
 * What a provider returns: normalised values plus the raw payload.
 */
final readonly class ProviderForecast
{
    /**
     * @param  list<HourlyValue>  $hourly
     * @param  list<DailyValue>  $daily
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public array $hourly,
        public array $daily,
        public array $rawPayload,
    ) {}
}
