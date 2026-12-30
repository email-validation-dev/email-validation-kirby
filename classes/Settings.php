<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby;

/**
 * The plugin's settings, read on the server only. Each comes from, first to last:
 *
 * - the environment, for the key and the region only: `EMAIL_VALIDATION_ORG_API_KEY`, `EMAIL_VALIDATION_ORG_REGION`
 *   (the web server's or PHP-FPM's environment);
 * - Kirby's options `email-validation-org.forms.<name>` in site/config/config.php.
 *
 * Names: `api_key`, `region` (us or eu: which of our two API hosts answers, same keys and credits; nothing set is us,
 * anything else checks nothing), `refuse` (the statuses a form refuses; none refuses nothing and sends nothing),
 * `stop_on_remove` (refuse the action `remove` too, whatever the status: known spam traps and complainers; not set: off),
 * `fail_closed` (refuse the address when no check could be made), `visitor_limit` and `site_limit` (checks sent per
 * visitor and for all visitors per clock hour; 0: no limit), `proxy_header` and `trusted_proxies` (where the visitor's
 * own address is read behind a reverse proxy).
 */
final class Settings
{
    /** Our two API hosts: the key never goes anywhere else. */
    public const HOSTS = ['us' => 'https://api.email-validation.org', 'eu' => 'https://api-eu.email-validation.org'];
    public const DEFAULT_VISITOR_LIMIT = 20;
    public const DEFAULT_SITE_LIMIT = 500;
    public const ENV_KEY = 'EMAIL_VALIDATION_ORG_API_KEY';
    public const ENV_REGION = 'EMAIL_VALIDATION_ORG_REGION';
    /** The plugin's name in Kirby and the prefix of its options. */
    public const PLUGIN = 'email-validation-org/forms';
    public const OPTIONS = 'email-validation-org.forms';
    /** Every name a setting may have. */
    public const NAMES = [
        'api_key', 'region', 'refuse', 'stop_on_remove', 'fail_closed', 'visitor_limit', 'site_limit', 'proxy_header',
        'trusted_proxies',
    ];

    /**
     * @param array<string, mixed> $values the settings by name
     */
    public function __construct(
        #[\SensitiveParameter] private array $values,
        #[\SensitiveParameter] private string $envKey = '',
        private ?string $envRegion = null
    ) {
    }

    /**
     * The settings of this site: Kirby's options, the environment over them for the key and the region.
     *
     * @param \Closure(string): mixed $option reads one Kirby option by its full name; null when it is not set
     */
    public static function from(\Closure $option): self
    {
        $values = [];
        foreach (self::NAMES as $name) {
            $value = $option(self::OPTIONS . '.' . $name);
            if ($value !== null) {
                $values[$name] = $value;
            }
        }
        $key = getenv(self::ENV_KEY);
        $region = getenv(self::ENV_REGION);
        return new self($values, is_string($key) ? $key : '', is_string($region) ? $region : null);
    }

    /** The key; one with a space, a line break or another control character in it counts as none (never a header). */
    public function apiKey(): string
    {
        $key = trim($this->envKey);
        if ($key === '') {
            $key = is_string($this->values['api_key'] ?? null) ? trim($this->values['api_key']) : '';
        }
        return preg_match('/\A[\x21-\x7E]{1,512}\z/', $key) === 1 ? $key : '';
    }

    public function hasKey(): bool
    {
        return $this->apiKey() !== '';
    }

    /**
     * Our US host when no region is set (environment first, then the option) or it is `us`, the EU one when it is `eu`.
     * Anything else, also a region that is set but blank, is '': nothing is sent, because we cannot tell where the
     * address may go.
     */
    public function host(): string
    {
        return self::HOSTS[self::evRegion($this->envRegion ?? $this->values['region'] ?? null)] ?? '';
    }

    /**
     * The region a setting names. Not set is `us`; `us` and `eu` count in any case, with spaces around. '' for any
     * other value, a blank one too: then nothing is checked.
     */
    public static function evRegion(mixed $value): string
    {
        if ($value === null) {
            return 'us';
        }
        $named = is_string($value) ? strtolower(trim($value)) : '';
        return in_array($named, ['us', 'eu'], true) ? $named : '';
    }

    /** @return list<string> */
    public function refused(): array
    {
        return Policy::refused($this->values['refuse'] ?? null);
    }

    public function stopOnRemove(): bool
    {
        return Policy::flag($this->values['stop_on_remove'] ?? false);
    }

    public function failClosed(): bool
    {
        return Policy::flag($this->values['fail_closed'] ?? false);
    }

    public function visitorLimit(): int
    {
        return self::limit($this->values['visitor_limit'] ?? null, self::DEFAULT_VISITOR_LIMIT);
    }

    public function siteLimit(): int
    {
        return self::limit($this->values['site_limit'] ?? null, self::DEFAULT_SITE_LIMIT);
    }

    /** The request header that holds the visitor's address behind a trusted proxy (e.g. X-Forwarded-For), or ''. */
    public function proxyHeader(): string
    {
        $header = $this->values['proxy_header'] ?? '';
        return is_string($header) && preg_match('/\A[A-Za-z0-9-]{1,64}\z/', trim($header)) === 1 ? trim($header) : '';
    }

    /** @return list<string> the proxies (addresses or CIDR ranges) whose proxy header is believed */
    public function trustedProxies(): array
    {
        return self::names($this->values['trusted_proxies'] ?? null);
    }

    /** A whole number of at least 0 (0: no limit); anything else is the default. */
    private static function limit(mixed $value, int $default): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A\d{1,9}\z/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return $default;
    }

    /**
     * A list of names: a list, or a string with one per line or
     * comma-separated. Anything else is none.
     *
     * @return list<string>
     */
    private static function names(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,]+/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '' && !in_array(trim($item), $out, true)) {
                $out[] = trim($item);
            }
        }
        return $out;
    }
}
