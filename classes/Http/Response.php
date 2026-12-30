<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby\Http;

/** An HTTP answer: the status, the headers (names in lower case) and the body. */
final class Response
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
