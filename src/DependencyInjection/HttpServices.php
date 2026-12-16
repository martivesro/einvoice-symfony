<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\DependencyInjection;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Finds the PSR-18 client and the PSR-17 factories for the services that
 * talk HTTP (the SAPI-SK clients and the Peppol lookup), the same way for
 * each: a configured service id, else the service registered under the
 * interface, else (for a factory) the PSR-18 client itself when it
 * implements the factory interface, as Symfony's Psr18Client does.
 *
 * @internal
 */
final class HttpServices
{
    public const INSTALL_HINT = 'Install a PSR-18 client and PSR-17 factories, for example "composer require symfony/http-client nyholm/psr7", or set "martive_einvoice.%s" to the id of a service that implements %s.';

    /**
     * @param string $configured the configured service id, or ""
     * @param string $hintPrefix the configuration path of the section, e.g. "sapi."
     *
     * @return array{string, ?string}|string the client's id and class, or why there is none
     */
    public static function client(ContainerBuilder $container, string $configured, string $hintPrefix): array|string
    {
        $httpClient = $configured !== '' ? $configured : ClientInterface::class;
        if (!$container->has($httpClient)) {
            return \sprintf('No PSR-18 HTTP client is available (no service "%s"). ', $httpClient)
                . \sprintf(self::INSTALL_HINT, $hintPrefix . 'http_client', ClientInterface::class);
        }
        $httpClass = self::classOf($container, $httpClient);
        if ($httpClass === Psr18Client::class && !self::symfonyPsr18ClientCanWork($container)) {
            return 'Symfony\'s Psr18Client needs a PSR-17 implementation, and none is installed. '
                . \sprintf(self::INSTALL_HINT, $hintPrefix . 'http_client', ClientInterface::class);
        }

        return [$httpClient, $httpClass];
    }

    /**
     * The id of a PSR-17 factory, or null when there is none.
     *
     * @param class-string $interface
     */
    public static function factory(ContainerBuilder $container, string $configured, string $interface, string $httpClient, ?string $httpClass): ?string
    {
        if ($configured !== '') {
            return $configured;
        }
        if ($container->has($interface)) {
            return $interface;
        }
        if ($httpClass !== null && \is_a($httpClass, $interface, true)) {
            return $httpClient;
        }

        return null;
    }

    public static function classOf(ContainerBuilder $container, string $id): ?string
    {
        $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());

        return \is_string($class) && \class_exists($class) ? $class : null;
    }

    /** Psr18Client finds its response and stream factories itself, or throws at runtime when it cannot. */
    private static function symfonyPsr18ClientCanWork(ContainerBuilder $container): bool
    {
        return ($container->has(ResponseFactoryInterface::class) && $container->has(StreamFactoryInterface::class))
            || \class_exists('Nyholm\\Psr7\\Factory\\Psr17Factory')
            || \class_exists('Http\\Discovery\\Psr17Factory');
    }
}
