<?php

namespace App\Weather\Providers;

use App\Weather\Exceptions\ProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Shared HTTP behaviour: timeout, retries for transient errors only, and one
 * exception type for every failure, with secrets removed from the message.
 */
abstract class HttpProvider implements WeatherProvider
{
    public function __construct(
        protected readonly string $key,
        protected readonly array $settings,
        protected readonly HttpFactory $http,
    ) {}

    public function key(): string
    {
        return $this->key;
    }

    /**
     * Values that must never appear in a stored error message.
     *
     * @return list<string>
     */
    protected function secrets(): array
    {
        return [];
    }

    /**
     * Turns an error response into a short, readable reason.
     */
    abstract protected function errorReason(Response $response): string;

    /**
     * @return array<string, mixed> decoded JSON body
     */
    protected function getJson(string $url, array $query): array
    {
        $http = config('weather.http');

        try {
            $response = $this->http
                ->acceptJson()
                ->timeout($http['timeout'])
                ->retry(
                    max(1, $http['retries'] + 1),
                    fn (int $attempt) => $http['retry_delay_ms'] * $attempt,
                    fn (Throwable $e) => $this->isTransient($e),
                    throw: false,
                )
                ->get($url, $query);
        } catch (ConnectionException $e) {
            throw new ProviderException($this->redact("{$this->key}: connection failed: {$e->getMessage()}"), previous: $e);
        }

        if ($response->failed()) {
            throw new ProviderException($this->redact(
                "{$this->key}: HTTP {$response->status()}: {$this->errorReason($response)}"
            ));
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw ProviderException::invalidPayload($this->key, 'response is not a JSON object');
        }

        return $json;
    }

    private function isTransient(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        if ($e instanceof RequestException) {
            $status = $e->response->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }

    private function redact(string $message): string
    {
        foreach (array_filter($this->secrets()) as $secret) {
            $message = str_replace($secret, '[redacted]', $message);
        }

        return $message;
    }

    /**
     * Reads a numeric value, keeping a missing value as null.
     */
    protected static function number(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            // The value itself is not echoed: errors are stored and served by the API.
            throw new ProviderException('invalid payload: non-numeric '.get_debug_type($value).' where a number was expected');
        }

        return (float) $value;
    }
}
