<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby;

/**
 * The API's five public statuses and which of them a form may refuse. `valid` is never refused. A form refuses
 * `invalid` and `disposable` unless the settings say otherwise.
 */
final class Policy
{
    /** The API vocabulary: `statuses`. */
    public const STATUSES = ['valid', 'invalid', 'catch_all', 'unknown', 'disposable'];
    /** The API vocabulary: `actions`. */
    public const ACTIONS = ['send', 'send_with_caution', 'remove', 'retry_later'];
    public const REFUSABLE = ['invalid', 'disposable', 'catch_all', 'unknown'];
    public const DEFAULT_REFUSED = ['invalid', 'disposable'];
    /** `unknown` reasons that are our side's, not the address's: a failed check, never a refusal of the address. */
    public const OUR_SIDE_REASONS = ['timeout', 'internal_error'];

    /** The stored form of "refuse none" (an empty choice must never turn back into the default). */
    public const NONE = 'none';

    /**
     * The statuses an option refuses: a comma-separated string ("invalid, disposable"), a list, or a map of status
     * to true or false, in REFUSABLE's order, without repeats; anything else in it (a typo,
     * `valid`) is left out. Null (never set) is the default; an empty list, '', 'none', false or nothing ticked
     * refuses none (never the default).
     *
     * @return list<string>
     */
    public static function refused(mixed $option): array
    {
        if ($option === null) {
            return self::DEFAULT_REFUSED;
        }
        if ($option === false) {
            return [];
        }
        if (is_string($option)) {
            $option = strtolower(trim($option)) === self::NONE ? [] : explode(',', $option);
        }
        if (!is_array($option)) {
            return self::DEFAULT_REFUSED;
        }
        $wanted = [];
        foreach ($option as $key => $item) {
            if (is_string($key)) {
                if (self::flag($item)) {
                    $wanted[] = strtolower(trim($key));
                }
            } elseif (is_string($item)) {
                $wanted[] = strtolower(trim($item));
            }
        }
        return array_values(array_filter(self::REFUSABLE, static fn (string $s): bool => in_array($s, $wanted, true)));
    }

    /** A value shaped like an address (one @, a local part, a domain with a dot, no spaces): only those are sent. */
    public static function looksLikeAddress(#[\SensitiveParameter] string $email): bool
    {
        return strlen($email) <= 254
            && preg_match('/\A[^@\s]{1,64}@[^@\s.][^@\s]*\.[^@\s]+\z/u', $email) === 1;
    }

    /** Booleans as settings give them: true, 1, '1', 'true', 'yes', 'on'. */
    public static function flag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
