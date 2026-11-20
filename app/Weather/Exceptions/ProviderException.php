<?php

namespace App\Weather\Exceptions;

use RuntimeException;

/**
 * Any failure to get a usable forecast from a provider: network error,
 * HTTP error, rejected API key, or a payload we cannot parse.
 */
class ProviderException extends RuntimeException
{
    public static function invalidPayload(string $provider, string $reason): self
    {
        return new self("{$provider}: invalid payload: {$reason}");
    }
}
