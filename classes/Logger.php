<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby;

/**
 * The plugin's log lines, written to PHP's error log (Kirby has no log of its own), each starting with
 * "email-validation.org: ". Lines hold no address, IP address or key.
 */
class Logger
{
    public const PREFIX = 'email-validation.org: ';

    public function warning(string $line): void
    {
        error_log(self::PREFIX . $line);
    }
}
