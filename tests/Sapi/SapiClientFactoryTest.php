<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Sapi;

use Martive\EInvoice\Country\Sk\ParticipantId;
use Martive\EInvoice\Country\Sk\Sapi\ClientCredentials;
use Martive\EInvoice\Country\Sk\Sapi\Exception\InvalidArgumentException;
use Martive\EInvoice\Country\Sk\Sapi\InMemoryTokenStore;
use Martive\EInvoice\Country\Sk\Sapi\ReceivedDocumentStatus;
use Martive\EInvoice\Country\Sk\Sapi\SapiOptions;
use Martive\EInvoiceBundle\Sapi\SapiClientFactory;
use Martive\EInvoiceBundle\Tests\App\FactoryHolder;
use Martive\EInvoiceBundle\Tests\App\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** The multi-tenant path: credentials come from the application's own storage at runtime. */
final class SapiClientFactoryTest extends SapiTestCase
{
    public function testBuildsAClientThatSendsTheExpectedRequests(): void
    {
        [$factory, $http] = $this->factory();

        $client = $factory->create(
            'https://ap.example/sapi/',
            new ClientCredentials('tenant-42', 'invented-tenant-secret'),
            '0245:2021234567',
        );
        $http->queue(self::token(), self::json(['documents' => [], 'nextPageToken' => 'next-1']));
        $page = $client->listReceivedPage(ReceivedDocumentStatus::Received, 10);

        self::assertSame('next-1', $page->nextPageToken);
        self::assertSame(2, $http->requestCount());
        self::assertTokenRequest($http->request(0), 'https://ap.example/sapi/auth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'tenant-42',
            'client_secret' => 'invented-tenant-secret',
        ]);
        self::assertListRequest($http->request(1), 'https://ap.example/sapi/document/receive?limit=10&status=RECEIVED', '0245:2021234567');
    }

    public function testClientsOfOneFactoryShareTheTokenOfAProviderAccount(): void
    {
        [$factory, $http] = $this->factory();
        $credentials = new ClientCredentials('tenant-42', 'invented-tenant-secret');

        $http->queue(self::token(), self::emptyList(), self::emptyList());
        $factory->create('https://ap.example/sapi', $credentials, '2021234567')->listReceivedPage();
        $factory->create('https://ap.example/sapi', $credentials, '2029876541')->listReceivedPage();

        self::assertSame(3, $http->requestCount());
        self::assertListRequest($http->request(2), 'https://ap.example/sapi/document/receive', '0245:2029876541');
    }

    public function testOptionsArePassedOn(): void
    {
        [$factory, $http] = $this->factory();

        $client = $factory->create(
            'https://ap.example/sapi',
            new ClientCredentials('tenant-42', 'invented-tenant-secret'),
            ParticipantId::fromDic('2021234567') ?? throw new \LogicException('Invalid test DIČ.'),
            new SapiOptions(tokenEndpoint: '/oauth2/token', extraHeaders: ['X-Tenant' => 't42']),
        );
        $http->queue(self::token(), self::emptyList());
        $client->listReceivedPage();

        self::assertSame('https://ap.example/sapi/oauth2/token', (string) $http->request(0)->getUri());
        self::assertListRequest($http->request(1), 'https://ap.example/sapi/document/receive', '0245:2021234567', ['X-Tenant' => 't42']);
    }

    public function testCreateWithSecretBuildsTheSameClientAndSharesTheTokenStore(): void
    {
        [$factory, $http] = $this->factory();

        $http->queue(self::token(), self::emptyList(), self::emptyList());
        $factory->createWithSecret('https://ap.example/sapi', 'tenant-42', 'invented-tenant-secret', '2021234567')->listReceivedPage();
        $factory->create('https://ap.example/sapi', new ClientCredentials('tenant-42', 'invented-tenant-secret'), '2021234567')->listReceivedPage();

        self::assertSame(3, $http->requestCount(), 'The second client reuses the token of the first.');
        self::assertTokenRequest($http->request(0), 'https://ap.example/sapi/auth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'tenant-42',
            'client_secret' => 'invented-tenant-secret',
        ]);
        self::assertInstanceOf(InMemoryTokenStore::class, $factory->tokenStore(), 'No token_store configured: in memory.');
    }

    public static function participants(): \Generator
    {
        yield 'scheme and DIČ' => ['0245:2021234567'];
        yield 'full Peppol form' => ['iso6523-actorid-upis::0245:2021234567'];
        yield 'bare DIČ' => ['2021234567'];
        yield 'DIČ with spaces' => ['20 2123 4567'];
    }

    #[DataProvider('participants')]
    public function testReadsTheParticipantForms(string $value): void
    {
        self::assertSame('0245:2021234567', (string) SapiClientFactory::participant($value));
    }

    public static function invalidParticipants(): \Generator
    {
        yield 'IČ DPH scheme' => ['9950:SK2021234567'];
        yield 'too short' => ['12345'];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidParticipants')]
    public function testRejectsAnythingElse(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        SapiClientFactory::participant($value);
    }

    /** @return array{SapiClientFactory, FakeHttpClient} */
    private function factory(): array
    {
        $container = $this->bootKernel(['sapi' => [
            'http_client' => self::FAKE_HTTP,
            'request_factory' => self::PSR17,
            'stream_factory' => self::PSR17,
        ]], configure: static function (ContainerBuilder $container): void {
            self::registerFakeHttp($container);
            $container->register(FactoryHolder::class)->setAutowired(true)->setPublic(true);
        })->getContainer();
        $holder = $container->get(FactoryHolder::class);
        self::assertInstanceOf(FactoryHolder::class, $holder);

        return [$holder->factory, self::http($container)];
    }
}
