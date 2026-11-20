<?php

use Illuminate\Support\Facades\Schedule;

// Hourly, but each location/provider pair is fetched only until it has one
// successful run for the day. The extra runs are cheap database checks that
// retry a failed fetch without waiting a whole day. Overlap is handled per
// pair by a short lock in ForecastCollector, which also expires after a crash.
Schedule::command('weather:collect')->hourly();
