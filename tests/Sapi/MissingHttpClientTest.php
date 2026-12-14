<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Sapi;

use Martive\EInvoiceBundle\Tests\App\FactoryHolder;
use Martive\EInvoiceBundle\Tests\App\ReaderHolder;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/** An application without symfony/http-client, simulated by turning it off. */
final class MissingHttpClientTest extends BundleTestCase
{
    private const NO_HTTP_CLIENT = ['http_client' => ['enabled' => false]];

    public function testAConfiguredClientFailsTheCompilationWithAnInstallHint(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The SAPI-SK client "default" cannot be built. No PSR-18 HTTP client is available (no service "Psr\Http\Client\ClientInterface"). Install a PSR-18 client and PSR-17 factories, for example "composer require symfony/http-client nyholm/psr7"');

        $this->bootKernel(['sapi' => [
            'base_url' => 'https://ap.example/sapi',
            'client_id' => 'erp-default',
            'client_secret' => 'invented-secret',
            'participant_id' => '0245:2021234567',
        ]], self::NO_HTTP_CLIENT);
    }

    public function testANamedClientIsNamedInTheMessage(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The SAPI-SK client "acme" cannot be built.');

        $this->bootKernel(['sapi' => ['clients' => ['acme' => [
            'base_url' => 'https://ap.example/sapi',
            'client_id' => 'acme-client',
            'client_secret' => 'invented-secret',
            'participant_id' => '2021234567',
        ]]]], self::NO_HTTP_CLIENT);
    }

    public function testTheBundleWorksWithoutAnHttpClientWhenNothingNeedsOne(): void
    {
        $holder = $this->bootKernel([], self::NO_HTTP_CLIENT)->getContainer()->get(ReaderHolder::class);

        self::assertInstanceOf(ReaderHolder::class, $holder);
    }

    public function testUsingTheFactoryFailsTheCompilationWithAnInstallHint(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The SapiClientFactory service cannot be built. No PSR-18 HTTP client is available');

        $this->bootKernel([], self::NO_HTTP_CLIENT, static function (ContainerBuilder $container): void {
            $container->register(FactoryHolder::class)->setAutowired(true)->setPublic(true);
        });
    }
}
