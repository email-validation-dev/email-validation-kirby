<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby\Http;

/**
 * Sends one HTTP request and returns the answer, whatever its status. Never follows a redirect (the Authorization
 * header must not travel to another host). Throws TransportException when no answer came.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     */
    public function send(
        string $method,
        string $url,
        array $headers,
        #[\SensitiveParameter] ?string $body,
        float $timeout,
        float $connectTimeout
    ): Response;
}
