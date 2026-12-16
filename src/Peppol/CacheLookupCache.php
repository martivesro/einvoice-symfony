<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Peppol;

use Martive\EInvoice\Peppol\Lookup\LookupCache;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Keeps Peppol lookup answers (SMP addresses, SMP bodies, "not registered")
 * in a PSR-6 cache pool, such as Symfony's "cache.app", so that they are
 * shared between requests and workers.
 *
 * The answers are public data, and their signatures are checked again on
 * every read, so the pool needs no more protection than any other cache.
 */
final readonly class CacheLookupCache implements LookupCache
{
    public function __construct(
        private CacheItemPoolInterface $cache,
        /** Prepended to every key, so lookup answers cannot collide with other entries of a shared pool. */
        private string $prefix = 'martive_einvoice.peppol.',
    ) {}

    public function get(string $key): ?string
    {
        $item = $this->cache->getItem($this->key($key));
        if (!$item->isHit()) {
            return null;
        }
        $value = $item->get();

        return \is_string($value) ? $value : null;
    }

    public function set(string $key, string $value, int $ttlSeconds): void
    {
        $this->cache->save($this->cache->getItem($this->key($key))->set($value)->expiresAfter($ttlSeconds));
    }

    /** The library's keys are short and free of reserved characters; hashing keeps the prefix from changing that. */
    private function key(string $key): string
    {
        return $this->prefix . \hash('sha256', $key);
    }
}
