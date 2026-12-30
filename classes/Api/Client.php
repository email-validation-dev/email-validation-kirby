<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby\Api;

use EmailValidationOrg\Kirby\Http\Response;
use EmailValidationOrg\Kirby\Http\Transport;
use EmailValidationOrg\Kirby\Http\TransportException;
use EmailValidationOrg\Kirby\Settings;

/**
 * The email-validation.org API call the plugin makes. The key goes only to our two API hosts, in the Authorization
 * header (Bearer); redirects are never followed; every call is sent once (a visitor is waiting: the caller decides
 * what a failure means). Every failure is an ApiException with the API's code and request id, never the key or an
 * address.
 */
class Client
{
    public const VERSION = '1.0.0';

    /** Seconds the API may spend on one check: its minimum (the API vocabulary: `validate_timeout_s`). */
    public const CHECK_TIMEOUT_S = 5;
    public const MIN_TIMEOUT = 5;
    public const MAX_TIMEOUT = 15;
    /** Seconds this site waits for that answer, all in (the check's budget plus the round trip). */
    public const CHECK_WIRE_S = 7.0;
    /** Seconds to open the connection, for every call. */
    public const CONNECT_S = 3.0;

    /** The API's error codes (the API vocabulary: `error_codes`); another code reads as unexpected_response. */
    public const ERROR_CODES = [
        'invalid_request', 'unauthorized', 'insufficient_credits', 'forbidden', 'forbidden_origin', 'not_found',
        'conflict', 'length_required', 'payload_too_large', 'rate_limited', 'abuse_throttled', 'key_daily_cap',
        'internal_error', 'service_unavailable', 'upstream_capacity',
    ];

    public function __construct(
        private Settings $settings,
        private Transport $transport
    ) {
    }

    /**
     * Checks one address (POST /v1/validate: one credit, none for a sandbox test address).
     *
     * @return array<string, mixed> the result: `status`, `reason`, `action`, …
     */
    public function validate(#[\SensitiveParameter] string $email): array
    {
        $body = json_encode(
            ['email' => $email, 'timeout' => self::CHECK_TIMEOUT_S],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        $out = self::keyFree($this->json('POST', '/v1/validate', $body, self::CHECK_WIRE_S), $this->settings->apiKey());
        if (!isset($out['status']) || !is_string($out['status'])) {
            throw self::unexpected(200);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function json(string $method, string $path, #[\SensitiveParameter] ?string $body, float $timeout): array
    {
        $key = $this->settings->apiKey();
        if ($key === '') {
            throw new ApiException(0, 'missing_key', 'No API key is set.');
        }
        $host = $this->settings->host();
        if (!in_array($host, Settings::HOSTS, true)) {
            // never: the host comes from the two constants; the key goes nowhere else
            throw new ApiException(0, 'invalid_request', 'Not an email-validation.org API host.');
        }
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $key,
            'User-Agent' => 'email-validation-kirby/' . self::VERSION,
        ];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        try {
            $response = $this->transport->send($method, $host . $path, $headers, $body, $timeout, self::CONNECT_S);
        } catch (TransportException $e) {
            throw new ApiException(0, $e->reason, $e->getMessage());
        }
        if ($response->status < 200 || $response->status >= 300) {
            // built here, where the key is no argument: before PHP 8.2 a trace keeps every argument
            [$code, $message, $requestId] = self::fromAnswer($response, $key);
            $retryAfter = self::retryAfter($response->header('retry-after'));
            throw new ApiException($response->status, $code, $message, $requestId, $retryAfter);
        }
        $decoded = json_decode($response->body, true);
        if (!is_array($decoded)) {
            throw self::unexpected($response->status, self::requestId($response, null, $key));
        }
        return $decoded;
    }

    // Only our own shapes pass from an answer: a known code, a request id of ours, a message, reason or suggestion that
    // holds no run of the key (a broken or hostile proxy in front of our API could quote back the request it saw).
    // The fields only: the caller builds the error, so no frame of its trace holds the key (PHP 8.0 and 8.1).
    /** @return array{string, string, ?string} the code, the message and the request id */
    private static function fromAnswer(Response $response, #[\SensitiveParameter] string $key): array
    {
        $code = 'unexpected_response';
        $message = 'Unexpected HTTP ' . $response->status . ' from the API.';
        $envelopeId = null;
        $decoded = json_decode($response->body, true);
        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $error = $decoded['error'];
            if (isset($error['code']) && is_string($error['code']) && in_array($error['code'], self::ERROR_CODES, true)) {
                $code = $error['code'];
                $message = isset($error['message']) && is_string($error['message']) ? $error['message'] : $code;
                if (self::sharesKey($message, $key)) {
                    $message = 'The API answered HTTP ' . $response->status . '.';
                }
            }
            if (isset($error['request_id'])) {
                $envelopeId = self::requestIdOf($error['request_id'], $key);
            }
        }
        return [$code, $message, self::requestId($response, $envelopeId, $key)];
    }

    private static function requestId(Response $response, ?string $fromEnvelope, #[\SensitiveParameter] string $key): ?string
    {
        return $fromEnvelope ?? self::requestIdOf($response->header('x-request-id'), $key);
    }

    /** True when `$text` holds 12 or more characters of the key in a row: such a value is never kept. */
    public static function sharesKey(string $text, #[\SensitiveParameter] string $key): bool
    {
        $run = 12;
        if (strlen($key) < $run) {
            return $key !== '' && strpos($text, $key) !== false;
        }
        for ($i = 0; $i + $run <= strlen($key); $i++) {
            if (strpos($text, substr($key, $i, $run)) !== false) {
                return true;
            }
        }
        return false;
    }

    /** A request id of our shape (`req_` and letters or digits), else null. */
    public static function requestIdOf($value, #[\SensitiveParameter] string $key): ?string
    {
        return is_string($value) && preg_match('/\Areq_[A-Za-z0-9]{1,60}\z/', $value) === 1 && !self::sharesKey($value, $key)
            ? $value : null;
    }

    /** A copy of a value without any string that holds a run of the key (dropped from arrays, lists renumbered). */
    private static function withoutKey($value, #[\SensitiveParameter] string $key)
    {
        if (is_string($value)) {
            return self::sharesKey($value, $key) ? null : $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $list = $value === [] || array_keys($value) === range(0, count($value) - 1);
        $copy = [];
        foreach ($value as $name => $v) {
            if (is_string($name) && self::sharesKey($name, $key)) {
                continue;
            }
            $kept = self::withoutKey($v, $key);
            if ($kept === null && $v !== null) {
                continue;
            }
            $copy[$name] = $kept;
        }
        return $list ? array_values($copy) : $copy;
    }

    /**
     * A 2xx answer without anything that quotes the key: such a field is dropped, the reason kept only in our shape
     * (lowercase and `_`), the request id only as ours; a dropped reason, request id or suggestion reads as null.
     *
     * @param array<mixed> $answer
     * @return array<mixed>
     */
    private static function keyFree(array $answer, #[\SensitiveParameter] string $key): array
    {
        $copy = self::withoutKey($answer, $key);
        foreach (['reason', 'request_id', 'did_you_mean'] as $name) {
            if (array_key_exists($name, $answer) && !array_key_exists($name, $copy)) {
                $copy[$name] = null;
            }
        }
        if (isset($copy['reason']) && (!is_string($copy['reason']) || preg_match('/\A[a-z_]{1,64}\z/', $copy['reason']) !== 1)) {
            $copy['reason'] = null;
        }
        if (isset($copy['request_id'])) {
            $copy['request_id'] = self::requestIdOf($copy['request_id'], $key);
        }
        return $copy;
    }

    /** Whole seconds from `Retry-After` (seconds, or an HTTP date), else null. */
    public static function retryAfter(?string $value, ?int $now = null): ?int
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (preg_match('/\A\d+\z/', $value) === 1) {
            return (int) $value;
        }
        $at = strtotime($value);
        if ($at === false) {
            return null;
        }
        return max(0, $at - ($now ?? time()));
    }

    private static function unexpected(int $status, ?string $requestId = null): ApiException
    {
        return new ApiException($status, 'unexpected_response', 'The API answered with something other than JSON.', $requestId);
    }
}
