<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Peppol;

use Martive\EInvoice\Exception\InvalidValueException;
use Martive\EInvoice\Peppol\Lookup\Dns\InMemoryDnsResolver;
use Martive\EInvoice\Peppol\Lookup\Dns\NaptrRecord;
use Martive\EInvoice\Peppol\Lookup\InMemoryLookupCache;
use Martive\EInvoice\Peppol\Lookup\ParticipantIdentifier;
use Martive\EInvoice\Peppol\Lookup\ParticipantLookup;
use Martive\EInvoice\Peppol\Lookup\PeppolNetwork;
use Martive\EInvoiceBundle\Tests\App\FakeHttpClient;
use Martive\EInvoiceBundle\Tests\App\LookupHolder;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * The ParticipantLookup service, wired from the configuration. DNS and HTTP
 * are fakes registered as services: no test touches the network. All
 * participants and addresses are invented.
 */
final class ParticipantLookupServiceTest extends BundleTestCase
{
    private const PARTICIPANT = '0245:2020123456';

    private const SMP = 'https://smp.vzorovy.example/smp';

    private const GROUP_URL = self::SMP . '/iso6523-actorid-upis%3A%3A0245%3A2020123456';

    private const DNS = 'test.dns';

    private const HTTP = 'test.http';

    private const PSR17 = 'test.psr17';

    private const CACHE = 'test.cache';

    public function testIsAutowirableWithTheApplicationsHttpClientAndTouchesNothingUntilUsed(): void
    {
        $holder = $this->bootKernel([], configure: self::registerHolder(...))->getContainer()->get(LookupHolder::class);

        self::assertInstanceOf(LookupHolder::class, $holder);
    }

    public function testUsesTheConfiguredServicesAndTheProductionNetwork(): void
    {
        $container = $this->container(self::fakes());
        self::http($container)->queue(self::serviceGroup());

        $group = self::lookup($container)->capabilities(self::PARTICIPANT);

        self::assertNotNull($group);
        self::assertSame([self::GROUP_URL], \array_map(static fn($r): string => (string) $r->getUri(), self::http($container)->requests));
        self::assertSame([self::dnsName(PeppolNetwork::Production)], self::dns($container)->queries);
    }

    public function testTheTestNetworkAsksTheTestSml(): void
    {
        $container = $this->container(['network' => 'test', ...self::fakes()]);

        self::assertTrue(self::lookup($container)->isRegistered(self::PARTICIPANT));
        self::assertSame([self::dnsName(PeppolNetwork::Test)], self::dns($container)->queries);
    }

    public function testAPsr6PoolCachesTheAnswers(): void
    {
        $container = $this->container(['cache' => self::CACHE, 'cache_ttl' => 600, ...self::fakes()]);
        $lookup = self::lookup($container);

        self::assertTrue($lookup->isRegistered(self::PARTICIPANT));
        self::assertTrue($lookup->isRegistered(self::PARTICIPANT));

        self::assertCount(1, self::dns($container)->queries, 'The second answer comes from the pool.');
        $pool = $container->get(self::CACHE);
        self::assertInstanceOf(ArrayAdapter::class, $pool);
        self::assertNotSame([], $pool->getValues());
    }

    public function testTheApplicationCachePoolCanBeUsed(): void
    {
        $container = $this->container(['cache' => 'cache.app', ...self::fakes()]);
        $lookup = self::lookup($container);

        $lookup->isRegistered(self::PARTICIPANT);
        $lookup->isRegistered(self::PARTICIPANT);

        self::assertCount(1, self::dns($container)->queries);
    }

    public function testALookupCacheServiceIsUsedAsItIs(): void
    {
        $container = $this->container(['cache' => 'test.lookup_cache', ...self::fakes()], static function (ContainerBuilder $c): void {
            $c->register('test.lookup_cache', InMemoryLookupCache::class)->setPublic(true);
        });
        $lookup = self::lookup($container);

        $lookup->isRegistered(self::PARTICIPANT);
        $lookup->isRegistered(self::PARTICIPANT);

        self::assertCount(1, self::dns($container)->queries);
    }

    public function testDnsOverHttpsGoesThroughTheHttpClient(): void
    {
        $container = $this->container([
            'dns_resolver' => 'doh',
            'doh_endpoint' => 'https://doh.vzorovy.example/dns-query',
            'require_dnssec' => true,
            'http_client' => self::HTTP,
            'request_factory' => self::PSR17,
        ]);
        self::http($container)->queue(new Response(200, ['Content-Type' => 'application/dns-json'], (string) \json_encode([
            'Status' => 0,
            'AD' => true,
            'Answer' => [['name' => self::dnsName(PeppolNetwork::Production), 'type' => 35, 'TTL' => 60, 'data' => '100 10 "U" "Meta:SMP" "!.*!' . self::SMP . '/!" .']],
        ])));

        self::assertSame(self::SMP, self::lookup($container)->smpUrl(self::PARTICIPANT));
        $request = self::http($container)->request(0);
        self::assertStringStartsWith('https://doh.vzorovy.example/dns-query?name=', (string) $request->getUri());
        self::assertSame('application/dns-json', $request->getHeaderLine('Accept'));
    }

    public function testDnsOverHttpsRefusesAnAnswerWithoutDnssecWhenRequired(): void
    {
        $container = $this->container(['dns_resolver' => 'doh', 'require_dnssec' => true, 'http_client' => self::HTTP, 'request_factory' => self::PSR17]);
        self::http($container)->queue(new Response(200, [], (string) \json_encode(['Status' => 0, 'AD' => false, 'Answer' => []])));

        $this->expectExceptionMessage('not DNSSEC-authenticated');
        self::lookup($container)->isRegistered(self::PARTICIPANT);
    }

    public function testTrustAnchorsAreReadWhenTheLookupIsFirstUsedNotWhenTheContainerIsBuilt(): void
    {
        $kernel = $this->bootKernel(['peppol_lookup' => ['trust_anchors' => [__DIR__ . '/missing-root.pem']]], configure: self::registerHolder(...));

        $this->expectException(InvalidValueException::class);
        $kernel->getContainer()->get(LookupHolder::class);
    }

    #[RequiresPhpExtension('openssl')]
    public function testTrustAnchorsAreReadFromFiles(): void
    {
        $file = \tempnam(\sys_get_temp_dir(), 'einvoice-anchor');
        self::assertIsString($file);
        \file_put_contents($file, self::selfSignedPem());
        try {
            $container = $this->container(['trust_anchors' => [$file], 'require_trusted_signature' => true, ...self::fakes()]);

            self::assertTrue(self::lookup($container)->isRegistered(self::PARTICIPANT));
        } finally {
            \unlink($file);
        }
    }

    public function testRequiringATrustedSignatureWithoutTrustAnchorsIsAConfigurationError(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"require_trusted_signature" needs "trust_anchors"');

        $this->bootKernel(['peppol_lookup' => ['require_trusted_signature' => true]]);
    }

    public function testAnUnknownNetworkIsAConfigurationError(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->bootKernel(['peppol_lookup' => ['network' => 'acceptance']]);
    }

    public function testWithoutAnHttpClientOnlyUsingTheLookupFails(): void
    {
        $this->bootKernel([], ['http_client' => ['enabled' => false]]);
        $this->tearDown();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The Peppol lookup cannot be built. No PSR-18 HTTP client is available');
        $this->bootKernel([], ['http_client' => ['enabled' => false]], self::registerHolder(...));
    }

    /** @return array<string, string> */
    private static function fakes(): array
    {
        return ['dns_resolver' => self::DNS, 'http_client' => self::HTTP, 'request_factory' => self::PSR17];
    }

    /**
     * @param array<string, mixed>                    $lookupConfig
     * @param (\Closure(ContainerBuilder): void)|null $configure
     */
    private function container(array $lookupConfig, ?\Closure $configure = null): ContainerInterface
    {
        return $this->bootKernel(['peppol_lookup' => $lookupConfig], configure: static function (ContainerBuilder $container) use ($configure, $lookupConfig): void {
            self::registerHolder($container);
            $network = PeppolNetwork::from(\is_string($lookupConfig['network'] ?? null) ? $lookupConfig['network'] : 'production');
            $container->register(self::DNS, InMemoryDnsResolver::class)
                ->addMethodCall('add', [self::dnsName($network), new Definition(NaptrRecord::class, [100, 10, 'U', 'Meta:SMP', '!.*!' . self::SMP . '/!'])])
                ->setPublic(true);
            $container->register(self::HTTP, FakeHttpClient::class)->setPublic(true);
            $container->register(self::PSR17, Psr17Factory::class);
            $container->register(self::CACHE, ArrayAdapter::class)->setPublic(true);
            if ($configure !== null) {
                $configure($container);
            }
        }, variant: \md5((string) \json_encode($lookupConfig)) . ($configure === null ? '' : 'c'))->getContainer();
    }

    private static function registerHolder(ContainerBuilder $container): void
    {
        $container->register(LookupHolder::class)->setAutowired(true)->setPublic(true);
    }

    private static function lookup(ContainerInterface $container): ParticipantLookup
    {
        $holder = $container->get(LookupHolder::class);
        self::assertInstanceOf(LookupHolder::class, $holder);

        return $holder->lookup;
    }

    private static function http(ContainerInterface $container): FakeHttpClient
    {
        $http = $container->get(self::HTTP);
        self::assertInstanceOf(FakeHttpClient::class, $http);

        return $http;
    }

    private static function dns(ContainerInterface $container): InMemoryDnsResolver
    {
        $dns = $container->get(self::DNS);
        self::assertInstanceOf(InMemoryDnsResolver::class, $dns);

        return $dns;
    }

    private static function dnsName(PeppolNetwork $network): string
    {
        return ParticipantIdentifier::from(self::PARTICIPANT)->dnsName($network->smlZone());
    }

    private static function serviceGroup(): Response
    {
        return new Response(200, ['Content-Type' => 'text/xml'], '<?xml version="1.0" encoding="UTF-8"?>'
            . '<smp:ServiceGroup xmlns:smp="http://busdox.org/serviceMetadata/publishing/1.0/" xmlns:id="http://busdox.org/transport/identifiers/1.0/">'
            . '<id:ParticipantIdentifier scheme="iso6523-actorid-upis">' . self::PARTICIPANT . '</id:ParticipantIdentifier>'
            . '<smp:ServiceMetadataReferenceCollection/>'
            . '</smp:ServiceGroup>');
    }

    private static function selfSignedPem(): string
    {
        $key = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $csrKey = $key; // taken by reference
        $csr = \openssl_csr_new(['commonName' => 'Invented test root'], $csrKey);
        self::assertNotFalse($csr);
        self::assertNotTrue($csr);
        $certificate = \openssl_csr_sign($csr, null, $key, 1);
        self::assertNotFalse($certificate);
        \openssl_x509_export($certificate, $pem);
        self::assertIsString($pem);

        return $pem;
    }
}
