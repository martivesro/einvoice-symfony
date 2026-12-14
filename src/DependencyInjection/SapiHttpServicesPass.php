<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\DependencyInjection;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Gives every SapiClientFactory definition its HTTP services, once every
 * bundle and the application have registered theirs.
 *
 * Defaults: the PSR-18 client registered as Psr\Http\Client\ClientInterface
 * (FrameworkBundle does so when symfony/http-client is installed); the PSR-17
 * request and stream factories registered under their interfaces, else the
 * PSR-18 client itself when it implements them (Symfony's Psr18Client does);
 * the PSR-20 clock registered as Psr\Clock\ClockInterface (symfony/clock),
 * else the library's system clock.
 *
 * When a configured SAPI client cannot get an HTTP client, compilation fails
 * with a message naming the packages to install. The SapiClientFactory
 * service on its own fails the same way, but only when something uses it.
 *
 * @internal
 */
final class SapiHttpServicesPass implements CompilerPassInterface
{
    public const TAG = 'martive_einvoice.sapi_client_factory';

    private const INSTALL_HINT = 'Install a PSR-18 client and PSR-17 factories, for example "composer require symfony/http-client nyholm/psr7", or set "martive_einvoice.sapi.%s" to the id of a service that implements %s.';

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $settings = self::settings($tags);
            $definition = $container->getDefinition($id);
            $error = $this->wire($container, $definition, $settings);
            if ($error === null) {
                continue;
            }
            if ($settings['clients'] !== '') {
                throw new LogicException(\sprintf('The SAPI-SK client "%s" cannot be built. %s', $settings['clients'], $error));
            }
            // Fails compilation only if the factory is used somewhere.
            $definition->addError(\sprintf('The SapiClientFactory service cannot be built. %s', $error));
        }
    }

    /**
     * @param array<string, string> $settings
     *
     * @return string|null why the definition cannot be wired, or null when it was
     */
    private function wire(ContainerBuilder $container, Definition $definition, array $settings): ?string
    {
        $httpClient = $settings['http_client'] !== '' ? $settings['http_client'] : ClientInterface::class;
        if (!$container->has($httpClient)) {
            return \sprintf('No PSR-18 HTTP client is available (no service "%s"). ', $httpClient)
                . \sprintf(self::INSTALL_HINT, 'http_client', ClientInterface::class);
        }
        $httpClass = self::classOf($container, $httpClient);
        if ($httpClass === Psr18Client::class && !self::symfonyPsr18ClientCanWork($container)) {
            return 'Symfony\'s Psr18Client needs a PSR-17 implementation, and none is installed. '
                . \sprintf(self::INSTALL_HINT, 'http_client', ClientInterface::class);
        }

        $arguments = [new Reference($httpClient)];
        foreach (['request_factory' => RequestFactoryInterface::class, 'stream_factory' => StreamFactoryInterface::class] as $key => $interface) {
            $factory = self::factory($container, $settings[$key], $interface, $httpClient, $httpClass);
            if ($factory === null) {
                return \sprintf('No PSR-17 %s is available. ', $interface) . \sprintf(self::INSTALL_HINT, $key, $interface);
            }
            $arguments[] = new Reference($factory);
        }

        if ($settings['clock'] !== '') {
            $arguments[] = new Reference($settings['clock']);
        } else {
            $arguments[] = $container->has(ClockInterface::class) ? new Reference(ClockInterface::class) : null;
        }
        $arguments[] = $settings['token_store'] !== '' ? new Reference($settings['token_store']) : null;

        $definition->setArguments($arguments);

        return null;
    }

    /** @param class-string $interface */
    private static function factory(ContainerBuilder $container, string $configured, string $interface, string $httpClient, ?string $httpClass): ?string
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

    /** Psr18Client finds its response and stream factories itself, or throws at runtime when it cannot. */
    private static function symfonyPsr18ClientCanWork(ContainerBuilder $container): bool
    {
        return ($container->has(ResponseFactoryInterface::class) && $container->has(StreamFactoryInterface::class))
            || \class_exists('Nyholm\\Psr7\\Factory\\Psr17Factory')
            || \class_exists('Http\\Discovery\\Psr17Factory');
    }

    private static function classOf(ContainerBuilder $container, string $id): ?string
    {
        $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass());

        return \is_string($class) && \class_exists($class) ? $class : null;
    }

    /**
     * @param array<array-key, mixed> $tags
     *
     * @return array{http_client: string, request_factory: string, stream_factory: string, clock: string, token_store: string, clients: string}
     */
    private static function settings(array $tags): array
    {
        $attributes = \is_array($tags[0] ?? null) ? $tags[0] : [];
        $read = static function (string $key) use ($attributes): string {
            $value = $attributes[$key] ?? '';

            return \is_string($value) ? $value : '';
        };

        return [
            'http_client' => $read('http_client'),
            'request_factory' => $read('request_factory'),
            'stream_factory' => $read('stream_factory'),
            'clock' => $read('clock'),
            'token_store' => $read('token_store'),
            'clients' => $read('clients'),
        ];
    }
}
