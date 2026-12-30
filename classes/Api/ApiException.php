<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby\Api;

/**
 * A call that did not succeed. `status` is the HTTP status (0 without an answer), `errorCode` the API's error code or
 * one of the client's (`timeout`, `connection_error`, `unexpected_response`, `missing_key`), `requestId` the API's
 * request id. The message never holds the key or an address.
 */
final class ApiException extends \RuntimeException
{
    public function __construct(
        public int $status,
        public string $errorCode,
        string $message,
        public ?string $requestId = null,
        public ?int $retryAfter = null
    ) {
        parent::__construct($message);
    }

    /** A short line for logs: the code, the HTTP status and the request id (never the key or an address). */
    public function summary(): string
    {
        return $this->errorCode . ($this->status > 0 ? ' (HTTP ' . $this->status . ')' : '')
            . ($this->requestId !== null ? ', request ' . $this->requestId : '');
    }
}
