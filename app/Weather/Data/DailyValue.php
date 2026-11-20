<?php

namespace App\Weather\Data;

/**
 * One daily forecast value, already normalised: the local calendar day of
 * the location (Y-m-d), °C, mm. These are the provider's own daily values,
 * not values we derive from the hourly data.
 */
final readonly class DailyValue
{
    public function __construct(
        public string $validOn,
        public ?float $temperatureMinC,
        public ?float $temperatureMaxC,
        public ?float $precipitationMm,
    ) {}
}
