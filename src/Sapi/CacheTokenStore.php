<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Sapi;

use Martive\EInvoice\Country\Sk\Sapi\AccessToken;
use Martive\EInvoice\Country\Sk\Sapi\TokenStore;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Keeps SAPI-SK access tokens in a PSR-6 cache pool, so that web requests
 * and workers share one token instead of each fetching its own.
 *
 * An access token is a credential: put it in a pool only your application
 * reads (not a cache shared with other applications), and prefer a pool
 * that is not written to disk in plain text where others can read it.
 *
 * Each entry expires with its token. The keys come from the SAPI client,
 * which derives them from the token URL, client id and scope, never from
 * the client secret.
 */
final readonly class CacheTokenStore implements TokenStore
{
    public function __construct(
        private CacheItemPoolInterface $cache,
        /** Prepended to every key, so tokens cannot collide with other entries of a shared pool. */
        private string $prefix = 'martive_einvoice.sapi_token.',
    ) {}

    public function get(string $key): ?AccessToken
    {
        $item = $this->cache->getItem($this->key($key));
        if (!$item->isHit()) {
            return null;
        }
        $value = $item->get();
        if (!\is_array($value) || !\is_string($value['value'] ?? null) || !\is_int($value['expires_at'] ?? null)) {
            // Written by something else, or by an older version: fetch a new token.
            return null;
        }

        return new AccessToken($value['value'], (new \DateTimeImmutable())->setTimestamp($value['expires_at']));
    }

    public function save(string $key, AccessToken $token): void
    {
        // A plain array rather than the object: nothing to unserialize into
        // a class, and the format does not depend on the library version.
        $item = $this->cache->getItem($this->key($key))
            ->set(['value' => $token->value, 'expires_at' => $token->expiresAt->getTimestamp()])
            ->expiresAt($token->expiresAt);
        $this->cache->save($item);
    }

    public function delete(string $key): void
    {
        $this->cache->deleteItem($this->key($key));
    }

    /** PSR-6 reserves {}()/\@: in keys; the client's keys use none of them, but a custom prefix might. */
    private function key(string $key): string
    {
        return \strtr($this->prefix . $key, '{}()/\@:', '________');
    }
}
