<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby;

/**
 * Whose address a request comes from, for the hourly limits. The visitor is the connection's address
 * (REMOTE_ADDR). A header (`proxy_header`, e.g. X-Forwarded-For or CF-Connecting-IP) is believed only when it came
 * from one of `trusted_proxies` (addresses or CIDR ranges); then the visitor is the right-most address in it that is
 * not a trusted proxy itself (anyone can put addresses at the left of X-Forwarded-For). A header that holds no
 * address leaves the connection's address.
 */
final class Visitor
{
    /**
     * @param array<string, mixed> $server $_SERVER
     */
    public static function address(array $server, Settings $settings): string
    {
        $remote = is_string($server['REMOTE_ADDR'] ?? null) ? self::plain(trim($server['REMOTE_ADDR'])) : '';
        $header = $settings->proxyHeader();
        $proxies = $settings->trustedProxies();
        if ($header === '' || $proxies === [] || !self::inAny($remote, $proxies)) {
            return $remote;
        }
        $value = $server['HTTP_' . strtoupper(str_replace('-', '_', $header))] ?? null;
        if (!is_string($value) || $value === '') {
            return $remote;
        }
        $hops = array_reverse(array_map(static fn (string $h): string => self::plain(self::withoutPort(trim($h))), explode(',', $value)));
        foreach ($hops as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                return $remote;
            }
            if (!self::inAny($hop, $proxies)) {
                return $hop;
            }
        }
        return $remote;
    }

    /** An IPv4-mapped IPv6 address (::ffff:a.b.c.d, a dual-stack listener) as its IPv4 address; anything else as given. */
    public static function plain(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = (string) inet_pton($ip);
            if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                return (string) inet_ntop(substr($packed, 12));
            }
        }
        return $ip;
    }

    /** A header hop without its port: 203.0.113.7:51234 and [2001:db8::1]:443 as the address. */
    public static function withoutPort(string $hop): string
    {
        if (preg_match('/\A\[([0-9A-Fa-f:.]+)\](?::\d+)?\z/', $hop, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/\A(\d{1,3}(?:\.\d{1,3}){3}):\d+\z/', $hop, $m) === 1) {
            return $m[1];
        }
        return $hop;
    }

    /** @param list<string> $ranges */
    public static function inAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::in($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    /** Whether an address is the given address or in the given CIDR range (IPv4 or IPv6). */
    public static function in(string $ip, string $range): bool
    {
        [$net, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];
        $ip = self::plain($ip);
        $net = trim($net);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || filter_var($net, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $packed = (string) inet_pton($ip);
        $netPacked = (string) inet_pton($net);
        if (strlen($netPacked) !== strlen($packed)) {
            return false;
        }
        $max = strlen($packed) * 8;
        if ($bits === null) {
            $bits = $max;
        } elseif (preg_match('/\A\d{1,3}\z/', trim($bits)) === 1 && (int) $bits <= $max) {
            $bits = (int) $bits;
        } else {
            return false;
        }
        $whole = intdiv($bits, 8);
        if (substr($packed, 0, $whole) !== substr($netPacked, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($packed[$whole]) & $mask) === (ord($netPacked[$whole]) & $mask);
    }
}
