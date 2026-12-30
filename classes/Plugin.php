<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby;

use EmailValidationOrg\Kirby\Api\Client;
use EmailValidationOrg\Kirby\Http\CurlTransport;
use EmailValidationOrg\Kirby\Http\Transport;
use EmailValidationOrg\Kirby\Store\KirbyCacheStore;

/**
 * What index.php hands to Kirby: one checker per request, made on the first check, so its answers and failures are
 * shared by every rule and field of the request.
 */
final class Plugin
{
    /** The rule's name in `invalid()` and `V::`. Lower case: Kirby compares names without case. */
    public const RULE = 'evemail';

    private static ?Checker $checker = null;
    private static ?Settings $settings = null;
    private static ?Transport $transport = null;
    private static ?\Closure $clock = null;

    /** One address, by the site's settings. */
    public static function check(#[\SensitiveParameter] string $email): Outcome
    {
        $settings = self::$settings ??= Settings::from(static fn (string $name): mixed => \kirby()->option($name));
        self::$checker ??= new Checker(
            $settings,
            new Client($settings, self::$transport ?? new CurlTransport()),
            new KirbyCacheStore(static fn (): object => \kirby()->cache(Settings::OPTIONS)),
            new Logger(),
            // derived from the API key, so the cache's entries cannot be matched to guessed addresses without it
            hash_hmac('sha256', 'email-validation-org store', $settings->apiKey()),
            self::$clock
        );
        return self::$checker->check($email, $settings->refused(), $settings->failClosed(), Visitor::address($_SERVER, $settings));
    }

    /**
     * The rule: false only for an address the settings refuse. A value that is not a text or not shaped like an
     * address passes, because Kirby's own `email` rule answers that.
     */
    public static function accepts(#[\SensitiveParameter] mixed $value): bool
    {
        return !is_string($value) || !self::check($value)->refused;
    }

    /** Starts afresh; the tests give a transport and a clock. */
    public static function reset(?Transport $transport = null, ?\Closure $clock = null): void
    {
        self::$checker = null;
        self::$settings = null;
        self::$transport = $transport;
        self::$clock = $clock;
    }
}
