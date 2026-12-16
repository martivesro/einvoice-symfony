<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Sapi;

use Martive\EInvoice\Country\Sk\Sapi\Exception\InvalidArgumentException;
use Martive\EInvoice\Country\Sk\Sapi\ReceivedDocumentStatus;
use Martive\EInvoice\Country\Sk\Sapi\SapiClient;
use Martive\EInvoiceBundle\Sapi\CacheTokenStore;
use Martive\EInvoiceBundle\Tests\App\DefaultSapiClientHolder;
use Martive\EInvoiceBundle\Tests\App\FakeHttpClient;
use Martive\EInvoiceBundle\Tests\App\SapiClientsHolder;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

final class SapiClientConfigTest extends SapiTestCase
{
    private const SECRET_ENV = 'MARTIVE_EINVOICE_TEST_SAPI_SECRET';

    private const DEFAULT_SECRET = 'invented-default-secret-5d1c';

    protected function setUp(): void
    {
        $_SERVER[self::SECRET_ENV] = self::DEFAULT_SECRET;
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::SECRET_ENV]);
        parent::tearDown();
    }

    public function testNoClientIsRegisteredWithoutConfiguration(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SapiClient/');

        $this->bootKernel(configure: static function (ContainerBuilder $container): void {
            $container->register(DefaultSapiClientHolder::class)->setAutowired(true)->setPublic(true);
        }, variant: 'no-client');
    }

    public function testTheDefaultAndANamedClientSendTheExpectedRequests(): void
    {
        $container = $this->bootKernel(self::config(), configure: static function (ContainerBuilder $container): void {
            self::registerFakeHttp($container);
            $container->register(SapiClientsHolder::class)->setAutowired(true)->setPublic(true);
        })->getContainer();
        $http = self::http($container);
        $clients = $container->get(SapiClientsHolder::class);
        self::assertInstanceOf(SapiClientsHolder::class, $clients);

        $http->queue(self::token(), self::emptyList());
        $clients->sapiClient->listReceivedPage(ReceivedDocumentStatus::Received, 50);

        self::assertSame(2, $http->requestCount());
        self::assertTokenRequest($http->request(0), 'https://ap.example/sapi/auth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'erp-default',
            'client_secret' => self::DEFAULT_SECRET,
        ]);
        self::assertListRequest($http->request(1), 'https://ap.example/sapi/document/receive?limit=50&status=RECEIVED', '0245:2021234567');
        self::assertSame('0245:2021234567', (string) $clients->sapiClient->participantId());

        $http->queue(self::token(), self::emptyList());
        $clients->acmeSapiClient->listReceivedPage(ReceivedDocumentStatus::Acknowledged);

        self::assertSame(4, $http->requestCount());
        self::assertTokenRequest($http->request(2), 'https://auth.other.example/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'acme-client',
            'client_secret' => 'invented-acme-secret',
            'scope' => 'document:receive',
        ], ['X-Tenant' => 'acme']);
        self::assertListRequest($http->request(3), 'https://other.example/sapi/document/receive?status=ACKNOWLEDGED', '0245:2029876541', ['X-Tenant' => 'acme']);
    }

    public function testASecretFromAnEnvVarIsNotWrittenIntoTheCompiledContainer(): void
    {
        $kernel = $this->bootKernel(self::config(), configure: static function (ContainerBuilder $container): void {
            self::registerFakeHttp($container);
            $container->register(SapiClientsHolder::class)->setAutowired(true)->setPublic(true);
        });

        $compiled = '';
        foreach ((new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($kernel->getCacheDir(), \FilesystemIterator::SKIP_DOTS))) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $compiled .= (string) \file_get_contents($file->getPathname());
        }
        self::assertStringContainsString(self::SECRET_ENV, $compiled);
        self::assertStringNotContainsString(self::DEFAULT_SECRET, $compiled);
    }

    public function testTheDefaultHttpServicesAndClockComeFromTheirInterfaces(): void
    {
        $container = $this->bootKernel(['sapi' => self::defaultClient()], configure: static function (ContainerBuilder $container): void {
            self::registerFakeHttp($container);
            $container->setAlias(ClientInterface::class, self::FAKE_HTTP);
            $container->setAlias(RequestFactoryInterface::class, self::PSR17);
            $container->setAlias(StreamFactoryInterface::class, self::PSR17);
            $container->register('test.clock', MockClock::class)->setArguments(['2027-01-15 09:00:00'])->setPublic(true);
            $container->setAlias(ClockInterface::class, 'test.clock');
            $container->register(DefaultSapiClientHolder::class)->setAutowired(true)->setPublic(true);
        }, variant: 'interfaces')->getContainer();
        $http = self::http($container);
        $client = $container->get(DefaultSapiClientHolder::class);
        self::assertInstanceOf(DefaultSapiClientHolder::class, $client);
        $clock = $container->get('test.clock');
        self::assertInstanceOf(MockClock::class, $clock);

        $http->queue(self::token(expiresIn: 900), self::emptyList(), self::emptyList());
        $client->client->listReceivedPage();
        $client->client->listReceivedPage();
        self::assertSame(3, $http->requestCount(), 'The token is reused while the clock says it is valid.');

        // Past the expiry (minus the refresh margin) on the injected clock.
        $clock->sleep(900);
        $http->queue(self::token(), self::emptyList());
        $client->client->listReceivedPage();
        self::assertSame(5, $http->requestCount());
        self::assertSame('POST', $http->request(3)->getMethod());
    }

    public function testSymfonysPsr18ClientServesAsClientAndFactories(): void
    {
        $container = $this->bootKernel(['sapi' => self::defaultClient()], configure: static function (ContainerBuilder $container): void {
            $container->register(DefaultSapiClientHolder::class)->setAutowired(true)->setPublic(true);
        }, variant: 'psr18')->getContainer();

        $holder = $container->get(DefaultSapiClientHolder::class);

        self::assertInstanceOf(DefaultSapiClientHolder::class, $holder);
        self::assertSame('0245:2021234567', (string) $holder->client->participantId());
    }

    public function testACacheTokenStoreSharesTheTokenBetweenContainers(): void
    {
        $pool = \sys_get_temp_dir() . '/martive-einvoice-bundle-pool-' . \bin2hex(\random_bytes(4));
        $configure = static function (ContainerBuilder $container) use ($pool): void {
            self::registerFakeHttp($container);
            $container->register('test.token_pool', FilesystemAdapter::class)->setArguments(['tokens', 0, $pool]);
            $container->register('test.token_store', CacheTokenStore::class)->setArguments([new Reference('test.token_pool')]);
            $container->register(DefaultSapiClientHolder::class)->setAutowired(true)->setPublic(true);
        };
        $config = ['sapi' => [...self::defaultClient(), 'http_client' => self::FAKE_HTTP, 'request_factory' => self::PSR17, 'stream_factory' => self::PSR17, 'token_store' => 'test.token_store']];

        try {
            // A first process fetches the token...
            $container = $this->bootKernel($config, configure: $configure, variant: 'cache')->getContainer();
            $holder = $container->get(DefaultSapiClientHolder::class);
            self::assertInstanceOf(DefaultSapiClientHolder::class, $holder);
            self::http($container)->queue(self::token(), self::emptyList());
            $holder->client->listReceivedPage();
            self::assertSame(2, self::http($container)->requestCount());
            $this->tearDown();

            // ...a second one, with a container of its own, reuses it.
            $container = $this->bootKernel($config, configure: $configure, variant: 'cache')->getContainer();
            $holder = $container->get(DefaultSapiClientHolder::class);
            self::assertInstanceOf(DefaultSapiClientHolder::class, $holder);
            $http = self::http($container);
            $http->queue(self::emptyList());
            $holder->client->listReceivedPage();
            self::assertSame(1, $http->requestCount());
            self::assertListRequest($http->request(0), 'https://ap.example/sapi/document/receive', '0245:2021234567');
        } finally {
            (new Filesystem())->remove($pool);
        }
    }

    public function testANamedClientCanUseServicesOfItsOwn(): void
    {
        $container = $this->bootKernel([
            'sapi' => [
                'clients' => [
                    'acme' => [...self::defaultClient(), 'http_client' => 'test.other_http', 'request_factory' => self::PSR17, 'stream_factory' => self::PSR17],
                ],
            ],
        ], configure: static function (ContainerBuilder $container): void {
            self::registerFakeHttp($container);
            $container->register('test.other_http', FakeHttpClient::class)->setPublic(true);
            $container->setAlias('test.acme', 'martive_einvoice.sapi.client.acme')->setPublic(true);
        }, variant: 'own')->getContainer();
        $other = $container->get('test.other_http');
        self::assertInstanceOf(FakeHttpClient::class, $other);
        $client = $container->get('test.acme');
        self::assertInstanceOf(SapiClient::class, $client);

        $other->queue(self::token(), self::emptyList());
        $client->listReceivedPage();

        self::assertSame(2, $other->requestCount());
        self::assertSame(0, self::http($container)->requestCount());
    }

    public function testAnIncompleteDefaultClientIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('needs all of base_url, client_id, client_secret and participant_id');

        $this->bootKernel(['sapi' => ['base_url' => 'https://ap.example/sapi', 'client_id' => 'erp-default']]);
    }

    public function testAnIncompleteNamedClientIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('A named SAPI client needs all of');

        $this->bootKernel(['sapi' => ['clients' => ['acme' => ['base_url' => 'https://ap.example/sapi']]]]);
    }

    public function testAnInvalidParticipantFailsWhenTheClientIsBuilt(): void
    {
        $container = $this->bootKernel(['sapi' => [...self::defaultClient(), 'participant_id' => '0088:123', 'http_client' => self::FAKE_HTTP, 'request_factory' => self::PSR17, 'stream_factory' => self::PSR17]], configure: static function (ContainerBuilder $container): void {
            self::registerFakeHttp($container);
            $container->register(DefaultSapiClientHolder::class)->setAutowired(true)->setPublic(true);
        }, variant: 'bad-participant')->getContainer();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"0088:123" is not a Slovak Peppol participant');
        $container->get(DefaultSapiClientHolder::class);
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        return [
            'sapi' => [
                ...self::defaultClient(),
                'client_secret' => '%env(' . self::SECRET_ENV . ')%',
                'http_client' => self::FAKE_HTTP,
                'request_factory' => self::PSR17,
                'stream_factory' => self::PSR17,
                'clients' => [
                    'acme' => [
                        'base_url' => 'https://other.example/sapi',
                        'client_id' => 'acme-client',
                        'client_secret' => 'invented-acme-secret',
                        'participant_id' => '2029876541',
                        'token_endpoint' => 'https://auth.other.example/oauth/token',
                        'scope' => 'document:receive',
                        'extra_headers' => ['X-Tenant' => 'acme'],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, string> */
    private static function defaultClient(): array
    {
        return [
            'base_url' => 'https://ap.example/sapi',
            'client_id' => 'erp-default',
            'client_secret' => self::DEFAULT_SECRET,
            'participant_id' => '0245:2021234567',
        ];
    }
}
