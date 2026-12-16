<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoiceBundle\MartiveEInvoiceBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\Kernel;

/**
 * The smallest application that loads the bundle: FrameworkBundle, this
 * bundle with the given configuration, and a public service that asks for
 * the reader by type, which proves it is autowirable. A test can change the
 * framework configuration and register services of its own.
 */
final class TestKernel extends Kernel
{
    /**
     * @param array<string, mixed>                 $bundleConfig
     * @param array<string, mixed>                 $frameworkConfig merged over the defaults below
     * @param (\Closure(ContainerBuilder): void)|null $configure      registers the test's own services
     * @param string                               $variant         tells containers apart whose closures differ
     * @param list<class-string<BundleInterface>>  $extraBundles    registered after this bundle, e.g. TwigBundle
     */
    public function __construct(
        private readonly array $bundleConfig = [],
        private readonly array $frameworkConfig = [],
        private readonly ?\Closure $configure = null,
        private readonly string $variant = '',
        private readonly array $extraBundles = [],
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new MartiveEInvoiceBundle();
        foreach ($this->extraBundles as $bundle) {
            yield new $bundle();
        }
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
                ...$this->frameworkConfig,
            ]);
            $container->loadFromExtension('martive_einvoice', $this->bundleConfig);

            $container->register(ReaderHolder::class)
                ->setAutowired(true)
                ->setPublic(true);

            if ($this->configure !== null) {
                ($this->configure)($container);
            }
        });
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    /** One cache per configuration, so kernels with different settings never share a container. */
    public function getCacheDir(): string
    {
        return self::varDir() . '/cache/' . \md5(\serialize([$this->bundleConfig, $this->frameworkConfig, $this->variant, $this->extraBundles]));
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
