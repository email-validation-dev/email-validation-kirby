<?php

declare(strict_types=1);

namespace EmailValidationOrg\Kirby\Store;

/**
 * The plugin's own Kirby cache (`cache` option of the plugin, by default files in site/cache). Kirby counts its time in
 * minutes and a cache that is switched off keeps nothing without saying so, so each entry is read back once: a store
 * that holds none is a failed store, and the checker sends nothing (the hourly limits could not be kept). A value that another visitor's form changed meanwhile is no failure. It is
 * opened on the first use, inside the checker's guard: Kirby throws when it cannot write the cache's folder.
 */
final class KirbyCacheStore implements Store
{
    /** @var \Kirby\Cache\Cache|null */
    private ?object $cache = null;

    /** @param \Closure(): \Kirby\Cache\Cache $open */
    public function __construct(private \Closure $open)
    {
    }

    private function cache(): object
    {
        return $this->cache ??= ($this->open)();
    }

    public function get(string $name): mixed
    {
        return $this->cache()->get($name);
    }

    public function set(string $name, array|string $value, int $seconds): bool
    {
        return $this->cache()->set($name, $value, (int) ceil($seconds / 60)) === true && $this->cache()->get($name) !== null;
    }
}
