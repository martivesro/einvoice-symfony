<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\DependencyInjection;

use Martive\EInvoice\Peppol\Lookup\LookupCache;
use Martive\EInvoiceBundle\Peppol\CacheLookupCache;
use Psr\Http\Message\RequestFactoryInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Gives the Peppol lookup (and the DNS over HTTPS resolver, when chosen) its
 * PSR-18 client and PSR-17 request factory, found as for the SAPI-SK
 * clients, and its cache: a LookupCache service as it is, any other service
 * (a PSR-6 pool such as "cache.app") wrapped in CacheLookupCache.
 *
 * Without an HTTP client the services stay registered but fail with a
 * message naming the packages to install, and only when something uses
 * them. Nothing here touches the network.
 *
 * @internal
 */
final class PeppolLookupServicesPass implements CompilerPassInterface
{
    /** On the services whose first two arguments are a PSR-18 client and a PSR-17 request factory. */
    public const TAG = 'martive_einvoice.peppol_http';

    /** The argument of ParticipantLookup that takes the cache. */
    public const CACHE_ARGUMENT = 5;

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $attributes = \is_array($tags[0] ?? null) ? $tags[0] : [];
            $read = static function (string $key) use ($attributes): string {
                $value = $attributes[$key] ?? '';

                return \is_string($value) ? $value : '';
            };
            $definition = $container->getDefinition($id);

            $error = self::wireHttp($container, $definition, $read('http_client'), $read('request_factory'));
            if ($error !== null) {
                $definition->addError(\sprintf('The Peppol lookup cannot be built. %s', $error));
            }

            $cache = $read('cache');
            if ($cache !== '') {
                $class = HttpServices::classOf($container, $cache);
                $definition->replaceArgument(self::CACHE_ARGUMENT, $class !== null && \is_a($class, LookupCache::class, true)
                    ? new Reference($cache)
                    : new Definition(CacheLookupCache::class, [new Reference($cache)]));
            }
        }
    }

    private static function wireHttp(ContainerBuilder $container, Definition $definition, string $httpClient, string $requestFactory): ?string
    {
        $client = HttpServices::client($container, $httpClient, 'peppol_lookup.');
        if (\is_string($client)) {
            return $client;
        }
        [$httpClient, $httpClass] = $client;
        $factory = HttpServices::factory($container, $requestFactory, RequestFactoryInterface::class, $httpClient, $httpClass);
        if ($factory === null) {
            return \sprintf('No PSR-17 %s is available. ', RequestFactoryInterface::class)
                . \sprintf(HttpServices::INSTALL_HINT, 'peppol_lookup.request_factory', RequestFactoryInterface::class);
        }
        $definition->replaceArgument(0, new Reference($httpClient));
        $definition->replaceArgument(1, new Reference($factory));

        return null;
    }
}
