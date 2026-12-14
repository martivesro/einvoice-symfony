<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Sapi;

use Martive\EInvoice\Country\Sk\Sapi\AccessToken;
use Martive\EInvoiceBundle\Sapi\CacheTokenStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CacheTokenStoreTest extends TestCase
{
    public function testSavesReadsAndDeletesATokenUnderAPrefixedKey(): void
    {
        $pool = new ArrayAdapter();
        $store = new CacheTokenStore($pool);
        $expiresAt = new \DateTimeImmutable('+10 minutes');

        self::assertNull($store->get('sapi-sk.abc'));
        $store->save('sapi-sk.abc', new AccessToken('eyJ.invented.sig', $expiresAt));

        $token = $store->get('sapi-sk.abc');
        self::assertNotNull($token);
        self::assertSame('eyJ.invented.sig', $token->value);
        self::assertSame($expiresAt->getTimestamp(), $token->expiresAt->getTimestamp());
        self::assertTrue($pool->hasItem('martive_einvoice.sapi_token.sapi-sk.abc'));

        $store->delete('sapi-sk.abc');
        self::assertNull($store->get('sapi-sk.abc'));
    }

    public function testTheEntryExpiresWithTheToken(): void
    {
        $store = new CacheTokenStore(new ArrayAdapter());

        $store->save('key', new AccessToken('eyJ.invented.sig', new \DateTimeImmutable('-1 second')));

        self::assertNull($store->get('key'));
    }

    public function testIgnoresEntriesItDidNotWrite(): void
    {
        $pool = new ArrayAdapter();
        $pool->save($pool->getItem('app.key')->set('something else'));

        self::assertNull((new CacheTokenStore($pool, 'app.'))->get('key'));
    }

    public function testReservedCharactersOfACustomPrefixAreReplaced(): void
    {
        $pool = new ArrayAdapter();
        $store = new CacheTokenStore($pool, 'tenant:{7}/');

        $store->save('key', new AccessToken('eyJ.invented.sig', new \DateTimeImmutable('+1 hour')));

        self::assertTrue($pool->hasItem('tenant__7__key'));
        self::assertNotNull($store->get('key'));
    }
}
