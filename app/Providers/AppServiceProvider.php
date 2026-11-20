<?php

namespace App\Providers;

use App\Weather\ForecastCollector;
use App\Weather\Providers\ProviderRegistry;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ProviderRegistry::class, fn ($app) => new ProviderRegistry(
            $app,
            $app['config']->get('weather.providers', []),
        ));

        $this->app->bind(ForecastCollector::class, fn ($app) => new ForecastCollector(
            (int) $app['config']->get('weather.collection.max_attempts_per_day'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
