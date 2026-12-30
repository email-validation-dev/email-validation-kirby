<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby;

use EmailValidationOrg\Kirby\Api\ApiException;
use EmailValidationOrg\Kirby\Api\Client;
use EmailValidationOrg\Kirby\Store\Store;

/**
 * One check of an address someone typed into a form (POST /v1/validate) and the decision the settings make of it. A
 * person waits for it, so it is one request with the API's shortest budget (5 s) and at most Client::CHECK_WIRE_S
 * (7 s) on the wire, never retried. It fails open: a check that cannot be made (no key, the API slow or out of reach,
 * no credits, a refused key) lets the form through, unless fail_closed is on. Nothing is sent for a value not shaped
 * like an address (the form's own email validation answers that), nor when nothing could be refused. A check that failed
 * is not sent again in the same request, and after a timeout or no connection none is sent in it.
 *
 * An answer is kept for an hour in the store (the plugin's own Kirby cache; entry: HMAC-SHA-256, keyed with a secret derived
 * from the API key, of the host and the address's name (Address), never the address; `unknown` is not kept), so a visitor
 * who sends the form again costs one credit. Checks are counted per clock hour as they are sent (failed and free ones too): one visitor (an
 * IPv4 address or an IPv6 /64) at most Settings::visitorLimit(), all visitors together at most Settings::siteLimit().
 * Beyond a limit nothing is sent and the form goes through (even with fail_closed: many visitors can share one
 * address behind a proxy, and a limit must not become a way to shut a form). Once the site's limit is reached nothing
 * more is written to the store that hour, so the plugin's own entries stay few (about two per check sent) and
 * visitors cannot flood the store to push a count out. A store that fails (Redis out of reach, a full disk) never
 * breaks a form: nothing is sent while it fails (the limits cannot be kept), the check counts as one that could not
 * be made (`cache_error`), and the form goes through, even with fail_closed: every honest visitor would be stopped.
 */
class Checker
{
    public const CACHE_SECONDS = 3600;
    /** Every cache entry's prefix; the rest of the name is a keyed hash. */
    public const PREFIX = 'evorg_';
    /** Hex digits of the keyed hash in an entry's name: PREFIX . 'r_' . 48 digits = 56 characters, PSR-16 allows 64. */
    public const HASH_HEX = 48;
    /** The longest cache key PSR-16 promises. */
    public const MAX_KEY = 64;
    /** A counter outlives its clock hour by an hour, then the store drops it. */
    private const COUNT_SECONDS = 7200;

    /** @var array<string, array{s: string, a: ?string, r: ?string, t: ?string}> this request's answers by cache entry */
    private array $memo = [];
    /** @var array<string, string> this request's failed checks by cache entry: the error code */
    private array $failed = [];
    /** @var string|null set when the API did not answer in this request (timeout, connection_error): no more tries */
    private ?string $down = null;
    /** Set when the cache store failed in this request: no check is sent (the limits cannot be kept). */
    private bool $cacheDown = false;
    /** Set once "no API key" was logged in this request. */
    private bool $saidNoKey = false;
    /** Set once a wrong region was logged in this request. */
    private bool $saidRegion = false;
    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(
        private Settings $settings,
        private Client $client,
        private Store $cache,
        private Logger $log,
        #[\SensitiveParameter] private string $hashKey,
        ?\Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @param list<string> $refused the statuses to refuse (Policy::refused())
     * @param bool $failClosed refuse the address when the check cannot be made
     * @param string $visitor who caused the check (an IP address, or 'unknown')
     */
    public function check(#[\SensitiveParameter] string $email, array $refused, bool $failClosed, string $visitor): Outcome
    {
        $email = trim($email);
        if (!Policy::looksLikeAddress($email)) {
            return Outcome::skipped();
        }
        $stopOnRemove = $this->settings->stopOnRemove();
        if ($refused === [] && !$stopOnRemove) {
            // nothing could be refused: no credit is spent
            return Outcome::skipped();
        }
        $host = $this->settings->host();
        if ($host === '') {
            if (!$this->saidRegion) {
                $this->saidRegion = true;
                $this->log->warning('The region is neither us nor eu; nothing is sent and forms are not checked.');
            }
            return Outcome::failed($failClosed, 'wrong_region');
        }
        $entry = self::PREFIX . 'r_' . $this->keyedHash($host . '|' . Address::name($email));
        $answer = $this->memo[$entry] ?? $this->cached($entry);
        if ($answer === null && $this->cacheDown) {
            // the store failed: the limits cannot be kept, so nothing is sent, and no form is stopped for it
            return Outcome::failed(false, 'cache_error');
        }
        if ($answer === null && ($error = $this->failed[$entry] ?? $this->down) !== null) {
            // failed once in this request (or the API did not answer at all): not sent again, so a person waits at
            // most one check's time
            return Outcome::failed($failClosed, $error);
        }
        if ($answer === null) {
            if (!$this->settings->hasKey()) {
                if (!$this->saidNoKey) {
                    // once per request, so a site whose key went missing does not go unchecked unnoticed
                    $this->saidNoKey = true;
                    $this->log->warning('No API key is set (EMAIL_VALIDATION_ORG_API_KEY or the api_key option); forms are not checked.');
                }
                return Outcome::failed($failClosed, 'missing_key');
            }
            try {
                $limited = $this->admit($visitor);
            } catch (\Throwable $e) {
                $this->cacheFailed($e);
                return Outcome::failed(false, 'cache_error');
            }
            if ($limited !== null) {
                // never refuses, even with fail_closed (see the class comment)
                return Outcome::failed(false, $limited);
            }
            try {
                $result = $this->client->validate($email);
            } catch (ApiException $e) {
                $this->log->warning('A form check could not be made: ' . $e->summary() . '.');
                $this->failed[$entry] = $e->errorCode;
                if ($e->status === 0 && in_array($e->errorCode, ['timeout', 'connection_error'], true)) {
                    $this->down = $e->errorCode;
                }
                return Outcome::failed($failClosed, $e->errorCode);
            }
            $status = in_array($result['status'], Policy::STATUSES, true) ? $result['status'] : 'unknown';
            $reason = isset($result['reason']) && is_string($result['reason']) ? $result['reason'] : null;
            $action = isset($result['action']) && in_array($result['action'], Policy::ACTIONS, true) ? $result['action'] : null;
            $answer = ['s' => $status, 'a' => $action, 'r' => $reason, 't' => gmdate('Y-m-d\TH:i:s\Z', ($this->clock)())];
            $this->memo[$entry] = $answer;
            if ($status !== 'unknown') {
                try {
                    if ($this->cache->set($entry, $answer, self::CACHE_SECONDS) !== true) {
                        throw new \RuntimeException('The store did not keep an answer.');
                    }
                } catch (\Throwable $e) {
                    // the answer stands; it is only not kept
                    $this->cacheFailed($e);
                }
            }
        }
        ['s' => $status, 'a' => $action, 'r' => $reason, 't' => $at] = $answer;
        if ($status === 'unknown' && in_array($reason, Policy::OUR_SIDE_REASONS, true)) {
            // our side ran out of time or failed: a failed check, not an answer about the address
            return new Outcome($failClosed, $status, $action, $reason, $at, $reason);
        }
        $remove = $stopOnRemove && $action === 'remove' && $status !== 'unknown';
        return new Outcome($remove || in_array($status, $refused, true), $status, $action, $reason, $at);
    }

    /**
     * The visitor an IP address stands for: an IPv4 address itself, an IPv6 address's /64 (one household or server
     * holds a whole /64 and could rotate through it), an IPv4-mapped IPv6 address its IPv4 address. Anything else (no
     * address) is one shared visitor.
     */
    public static function visitorBucket(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $ip;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                // an IPv4 client on a dual-stack socket (::ffff:a.b.c.d): the IPv4 address itself
                return (string) inet_ntop(substr($packed, 12));
            }
            if ($packed !== false) {
                return bin2hex(substr($packed, 0, 8)) . '::/64';
            }
        }
        return 'unknown';
    }

    /**
     * Counts one check about to be sent against the hour's limits: null when it may be sent, else why not (`visitor_limit`,
     * `site_limit`). The site's count is read first: once it is full nothing is written at all.
     */
    private function admit(string $visitor): ?string
    {
        $hour = intdiv(($this->clock)(), 3600);
        $siteLimit = $this->settings->siteLimit();
        $siteEntry = self::PREFIX . 's_' . $this->keyedHash('site|' . $hour);
        if ($siteLimit > 0 && $this->current($siteEntry) >= $siteLimit) {
            return 'site_limit';
        }
        $visitorLimit = $this->settings->visitorLimit();
        $visitorEntry = null;
        if ($visitorLimit > 0) {
            $visitorEntry = self::PREFIX . 'v_' . $this->keyedHash('visitor|' . self::visitorBucket($visitor) . '|' . $hour);
            $n = $this->count($visitorEntry);
            if ($n > $visitorLimit) {
                if ($n === $visitorLimit + 1) {
                    // once per visitor and hour, without the address: behind a proxy the plugin does not trust
                    // (proxy_header, trusted_proxies) every visitor shares one address and this limit
                    $this->log->warning('A visitor reached the limit of ' . $visitorLimit . ' checks this hour; their forms go through unchecked until the hour ends. Behind a reverse proxy, set proxy_header and trusted_proxies so the plugin sees each visitor\'s own address.');
                }
                return 'visitor_limit';
            }
        }
        if ($siteLimit > 0) {
            $n = $this->count($siteEntry);
            if ($n > $siteLimit) {
                if ($visitorEntry !== null) {
                    // not sent: the visitor's count is given back
                    $this->cache->set($visitorEntry, (string) max(0, $this->current($visitorEntry) - 1), self::COUNT_SECONDS);
                }
                return 'site_limit';
            }
            if ($n === $siteLimit) {
                $this->log->warning('The site reached its limit of ' . $siteLimit . ' checks this hour; forms go through unchecked until the hour ends.');
            }
        }
        return null;
    }

    /**
     * Adds one to a counter of this hour and returns the new count. PSR-16 has no atomic increment: two requests at the
     * same instant can both count once, so a limit can be passed by as many checks as arrive together (a few).
     */
    private function count(string $entry): int
    {
        $n = $this->current($entry);
        if ($n === PHP_INT_MAX) {
            // a counter that cannot be read as a number: treated as over every limit (nothing is spent)
            return $n;
        }
        ++$n;
        if ($this->cache->set($entry, (string) $n, self::COUNT_SECONDS) !== true) {
            // a store that cannot write (PSR-16 set() answered false): a store
            // failure, so nothing is sent (`cache_error`) and the form goes through
            throw new \RuntimeException('The cache store did not keep a counter.');
        }
        return $n;
    }

    /**
     * A counter's value: 0 when absent, PHP_INT_MAX when it holds something that
     * is not a count.
     */
    private function current(string $entry): int
    {
        $n = $this->cache->get($entry);
        if ($n === null) {
            return 0;
        }
        if (is_int($n) && $n >= 0) {
            return $n;
        }
        return is_string($n) && preg_match('/\A\d{1,18}\z/', $n) === 1 ? (int) $n : PHP_INT_MAX;
    }

    /**
     * A cache entry's name: HMAC-SHA-256 keyed with a secret derived from the API key, so an entry cannot be matched
     * to a guessed address or IP address without that key; its first HASH_HEX hex digits (192 bits), so a whole name
     * stays within PSR-16's 64 characters .
     */
    private function keyedHash(#[\SensitiveParameter] string $value): string
    {
        return substr(hash_hmac('sha256', $value, $this->hashKey !== '' ? $this->hashKey : 'email-validation-org'), 0, self::HASH_HEX);
    }

    /**
     * The store failed (Redis out of reach, a full disk). Logged once per request with the exception's class
     * only (its message can hold a host or a query), never thrown at the form.
     */
    private function cacheFailed(\Throwable $e): void
    {
        if (!$this->cacheDown) {
            $this->log->warning('The cache store failed (' . get_class($e) . '); forms are not checked while it fails.');
        }
        $this->cacheDown = true;
    }

    /** @return array{s: string, a: ?string, r: ?string, t: ?string}|null */
    private function cached(string $entry): ?array
    {
        if ($this->cacheDown) {
            return null;
        }
        try {
            $data = $this->cache->get($entry);
        } catch (\Throwable $e) {
            $this->cacheFailed($e);
            return null;
        }
        if (!is_array($data) || !isset($data['s']) || !in_array($data['s'], Policy::STATUSES, true)) {
            return null;
        }
        $text = static fn (string $k): ?string => isset($data[$k]) && is_string($data[$k]) && $data[$k] !== '' ? $data[$k] : null;
        $answer = ['s' => $data['s'], 'a' => $text('a'), 'r' => $text('r'), 't' => $text('t')];
        $this->memo[$entry] = $answer;
        return $answer;
    }
}
