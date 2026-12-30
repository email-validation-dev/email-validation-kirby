<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby\Http;

/** No answer came: `reason` is `timeout` or `connection_error`. The message never holds the key or an address. */
final class TransportException extends \RuntimeException
{
    public function __construct(public string $reason)
    {
        parent::__construct($reason === 'timeout' ? 'The API did not answer in time.' : 'The API could not be reached.');
    }
}
