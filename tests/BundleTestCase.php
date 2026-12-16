<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests;

use Martive\EInvoiceBundle\Tests\App\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;

/**
 * Boots TestKernel with a given bundle configuration and cleans up after.
 *
 * Not FrameworkBundle's KernelTestCase: that one boots a single kernel class
 * with fixed options, and these tests need a different configuration each.
 */
abstract class BundleTestCase extends TestCase
{
    private ?TestKernel $kernel = null;

    /** @var callable|null */
    private $exceptionHandlerBeforeBoot;

    protected function tearDown(): void
    {
        if ($this->kernel === null) {
            return;
        }
        $this->kernel->shutdown();
        $this->kernel = null;
        (new Filesystem())->remove(TestKernel::varDir());

        // FrameworkBundle registers Symfony's ErrorHandler on boot. Early 6.4
        // releases of symfony/error-handler also install an exception handler
        // that nothing removes, which PHPUnit reports as a risky test.
        // Unwind to the handler that was there before the kernel booted.
        for ($i = 0; $i < 10 && self::currentExceptionHandler() !== $this->exceptionHandlerBeforeBoot; ++$i) {
            \restore_exception_handler();
        }
    }

    /**
     * @param array<string, mixed>                 $bundleConfig
     * @param array<string, mixed>                 $frameworkConfig
     * @param (\Closure(ContainerBuilder): void)|null $configure
     * @param list<class-string<BundleInterface>>  $extraBundles
     */
    protected function bootKernel(
        array $bundleConfig = [],
        array $frameworkConfig = [],
        ?\Closure $configure = null,
        string $variant = '',
        array $extraBundles = [],
    ): TestKernel {
        $this->exceptionHandlerBeforeBoot = self::currentExceptionHandler();
        $this->kernel = new TestKernel($bundleConfig, $frameworkConfig, $configure, $variant, $extraBundles);
        $this->kernel->boot();

        return $this->kernel;
    }

    /** PHP has no getter for the exception handler before 8.5; setting one returns the previous. */
    private static function currentExceptionHandler(): ?callable
    {
        $handler = \set_exception_handler(null);
        \restore_exception_handler();

        return $handler;
    }
}
