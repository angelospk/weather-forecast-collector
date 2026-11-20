<?php

namespace App\Weather\Data;

use Carbon\CarbonImmutable;

/**
 * One hourly forecast value, already normalised: UTC time, °C, mm.
 */
final readonly class HourlyValue
{
    public function __construct(
        public CarbonImmutable $validAt,
        public ?float $temperatureC,
        public ?float $precipitationMm,
    ) {}
}
