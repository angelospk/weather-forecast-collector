<?php

namespace App\Weather\Providers;

use Illuminate\Contracts\Container\Container;

/**
 * Builds the configured providers from config/weather.php.
 */
class ProviderRegistry
{
    public function __construct(
        private readonly Container $container,
        private readonly array $config,
    ) {}

    /**
     * Providers that are enabled and fully configured, keyed by provider key.
     *
     * @return array<string, WeatherProvider>
     */
    public function active(): array
    {
        $providers = [];

        foreach ($this->config as $key => $settings) {
            if (! ($settings['enabled'] ?? false) || $this->missingSettings($settings) !== []) {
                continue;
            }

            $providers[$key] = $this->container->make($settings['class'], [
                'key' => $key,
                'settings' => $settings,
            ]);
        }

        return $providers;
    }

    /**
     * Enabled providers that cannot run, with the reason.
     *
     * @return array<string, string>
     */
    public function misconfigured(): array
    {
        $problems = [];

        foreach ($this->config as $key => $settings) {
            if (! ($settings['enabled'] ?? false)) {
                continue;
            }

            $missing = $this->missingSettings($settings);
            if ($missing !== []) {
                $problems[$key] = 'missing setting(s): '.implode(', ', $missing);
            }
        }

        return $problems;
    }

    /**
     * Every provider key the application knows about, enabled or not.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->config);
    }

    private function missingSettings(array $settings): array
    {
        return array_values(array_filter(
            $settings['required'] ?? [],
            fn (string $name) => blank($settings[$name] ?? null),
        ));
    }
}
