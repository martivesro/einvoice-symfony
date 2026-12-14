<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Sapi;

use Martive\EInvoiceBundle\Tests\App\FakeHttpClient;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Registers a recording fake PSR-18 client and PSR-17 factories, and helps
 * assert the exact requests the SAPI-SK client sends. All credentials,
 * tokens and participants are invented.
 */
abstract class SapiTestCase extends BundleTestCase
{
    protected const FAKE_HTTP = 'test.fake_http_client';

    protected const PSR17 = 'test.psr17_factory';

    protected const TOKEN = 'eyJ.invented-token.sig';

    protected static function registerFakeHttp(ContainerBuilder $container): void
    {
        $container->register(self::FAKE_HTTP, FakeHttpClient::class)->setPublic(true);
        $container->register(self::PSR17, Psr17Factory::class);
    }

    protected static function http(ContainerInterface $container): FakeHttpClient
    {
        $http = $container->get(self::FAKE_HTTP);
        self::assertInstanceOf(FakeHttpClient::class, $http);

        return $http;
    }

    protected static function token(string $value = self::TOKEN, int $expiresIn = 900): ResponseInterface
    {
        return self::json(['access_token' => $value, 'token_type' => 'Bearer', 'expires_in' => $expiresIn]);
    }

    protected static function emptyList(): ResponseInterface
    {
        return self::json(['documents' => []]);
    }

    /** @param array<string, mixed> $body */
    protected static function json(array $body): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) \json_encode($body));
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    protected static function assertTokenRequest(RequestInterface $request, string $url, array $fields, array $headers = []): void
    {
        self::assertSame('POST', $request->getMethod());
        self::assertSame($url, (string) $request->getUri());
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertSame($fields, \json_decode((string) $request->getBody(), true, 8, \JSON_THROW_ON_ERROR));
        foreach ($headers as $name => $value) {
            self::assertSame($value, $request->getHeaderLine($name));
        }
    }

    /** @param array<string, string> $headers */
    protected static function assertListRequest(RequestInterface $request, string $url, string $participant, array $headers = []): void
    {
        self::assertSame('GET', $request->getMethod());
        self::assertSame($url, (string) $request->getUri());
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        self::assertSame($participant, $request->getHeaderLine('X-Peppol-Participant-Id'));
        foreach ($headers as $name => $value) {
            self::assertSame($value, $request->getHeaderLine($name));
        }
    }
}
