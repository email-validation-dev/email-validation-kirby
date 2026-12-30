<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby;

/**
 * An address's name: the same for two spellings of one address, so it is checked and paid once. Before the last `@`
 * only A to Z become lower case; the domain is in lower case but for its characters from U+0530 on. A domain that then holds a final sigma or is not in
 * Unicode's NFC form keeps its typed form, with a mark (a space at the end, which no address has).
 */
final class Address
{
    public static function name(#[\SensitiveParameter] string $email): string
    {
        $email = trim($email);
        $at = strrpos($email, '@');
        $at = $at === false ? 0 : $at + 1;
        $local = strtr(substr($email, 0, $at), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        $typed = substr($email, $at);
        if (preg_match('/[^\x00-\x7F]/', $typed) !== 1) {
            return $local . strtolower($typed);
        }
        if (!function_exists('mb_strtolower')) {
            return $local . $typed . ' ';
        }
        // from U+0530 on (but for U+1E00 to U+1EFF) as typed: Unicode still changes those pairs
        $domain = preg_replace_callback(
            '/[^\x{0530}-\x{1DFF}\x{1F00}-\x{10FFFF}]+/u',
            static fn (array $part): string => mb_strtolower($part[0], 'UTF-8'),
            $typed
        );
        if ($domain === null) {
            return $local . $typed . ' '; // no valid UTF-8
        }
        // without PHP's intl extension nobody can say whether a combining mark could be composed: typed form then
        $composed = class_exists(\Normalizer::class)
            ? \Normalizer::isNormalized($domain, \Normalizer::FORM_C)
            : preg_match('/\p{M}/u', $domain) === 0;
        return str_contains($domain, "\u{03C2}") || !$composed ? $local . $typed . ' ' : $local . $domain;
    }
}
