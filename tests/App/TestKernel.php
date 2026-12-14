<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoiceBundle\MartiveEInvoiceBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

/**
 * The smallest application that loads the bundle: FrameworkBundle, this
 * bundle with the given configuration, and a public service that asks for
 * the reader by type, which proves it is autowirable.
 */
final class TestKernel extends Kernel
{
    /** @param array<string, mixed> $bundleConfig */
    public function __construct(
        private readonly array $bundleConfig = [],
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new MartiveEInvoiceBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'secret' => 'test',
                'test' => true,
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => true],
            ]);
            $container->loadFromExtension('martive_einvoice', $this->bundleConfig);

            $container->register(ReaderHolder::class)
                ->setAutowired(true)
                ->setPublic(true);
        });
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    /** One cache per configuration, so kernels with different settings never share a container. */
    public function getCacheDir(): string
    {
        return self::varDir() . '/cache/' . \md5(\serialize($this->bundleConfig));
    }

    public function getLogDir(): string
    {
        return self::varDir() . '/log';
    }

    public static function varDir(): string
    {
        return \sys_get_temp_dir() . '/martive-einvoice-bundle-tests';
    }
}
