<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby\Http;

/**
 * The transport: PHP's curl extension, one request per call, no HTTP client library (so no client middleware, debug
 * logger or profiler that could record the key or the address in the body). Redirects are never followed
 * (CURLOPT_FOLLOWLOCATION off: the Authorization header cannot travel to another host), only HTTPS is spoken, verbose
 * output is off, the certificate is verified, and there is a whole-request and a connect time limit. Any status is
 * an answer (the caller reads the API's error envelope).
 *
 * The curl functions are called unqualified on purpose: the tests stand in for them in this namespace.
 */
class CurlTransport implements Transport
{
    public function send(
        string $method,
        string $url,
        array $headers,
        #[\SensitiveParameter] ?string $body,
        float $timeout,
        float $connectTimeout
    ): Response {
        if (!extension_loaded('curl')) {
            throw new TransportException('connection_error');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $received = [];
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('connection_error');
        }
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_VERBOSE => false,
            CURLOPT_TIMEOUT_MS => (int) round($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($connectTimeout * 1000),
            CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    if (in_array($name, ['x-request-id', 'retry-after', 'content-type'], true)) {
                        $received[$name] = trim($parts[1]);
                    }
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        $answer = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($answer === false || $errno !== 0 || $status === 0) {
            // the message (curl_error) can name the host: only the kind of failure goes on
            throw new TransportException($errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'connection_error');
        }
        return new Response($status, $received, is_string($answer) ? $answer : '');
    }
}
