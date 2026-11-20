<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Weather\ForecastCollector;
use App\Weather\Providers\ProviderRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CollectForecasts extends Command
{
    protected $signature = 'weather:collect
        {--location=* : Only these location ids}
        {--provider=* : Only these provider keys}
        {--force : Fetch again even if today already succeeded}';

    protected $description = 'Fetch and store today\'s forecast for every active location and provider';

    public function handle(ProviderRegistry $registry, ForecastCollector $collector): int
    {
        foreach ($registry->misconfigured() as $key => $problem) {
            $this->warn("Skipping provider {$key}: {$problem}");
            Log::warning('Weather provider skipped', ['provider' => $key, 'problem' => $problem]);
        }

        $providers = $registry->active();
        if ($only = $this->option('provider')) {
            $providers = array_intersect_key($providers, array_flip($only));
        }

        $locations = Location::active()
            ->when($this->option('location'), fn ($q, $ids) => $q->whereKey($ids))
            ->orderBy('id')
            ->get();

        if ($providers === [] || $locations->isEmpty()) {
            $this->error('Nothing to collect: no active provider or location.');

            return self::FAILURE;
        }

        $rows = [];
        $failed = false;

        foreach ($locations as $location) {
            foreach ($providers as $provider) {
                // One provider failing must never stop the others.
                ['outcome' => $outcome, 'run' => $run] = $collector->collect($location, $provider, (bool) $this->option('force'));
                $failed = $failed || $outcome === ForecastCollector::OUTCOME_FAILED;

                $rows[] = $run === null
                    ? [$location->name, $provider->key(), '', $outcome, '', 'already being collected']
                    : [$location->name, $provider->key(), $run->issued_on->toDateString(), $outcome, $run->attempts, $run->error ?? ''];
            }
        }

        $this->table(['Location', 'Provider', 'Issued on', 'Outcome', 'Attempts', 'Error'], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
