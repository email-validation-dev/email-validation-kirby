<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby\Store;

/**
 * Where the plugin keeps its answers and hourly counters. An entry's name is a keyed hash, never an address or an IP
 * address. A store that fails throws (a read) or answers false (a write): the checker then sends nothing.
 */
interface Store
{
    /** The entry's value (an array or a string), or null when it is absent or expired. */
    public function get(string $name): mixed;

    /**
     * Keeps a value for `$seconds`.
     *
     * @param array<string, mixed>|string $value
     * @return bool false when the store did not keep it
     */
    public function set(string $name, array|string $value, int $seconds): bool;
}
