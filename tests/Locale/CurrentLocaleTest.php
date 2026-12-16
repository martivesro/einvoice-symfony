<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Locale;

use Martive\EInvoiceBundle\Locale\CurrentLocale;
use Martive\EInvoiceBundle\Tests\App\FeaturesHolder;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\Translator;

final class CurrentLocaleTest extends BundleTestCase
{
    public function testIsEnglishByDefault(): void
    {
        self::assertSame('en', $this->holder()->currentLocale->get());
    }

    public function testFollowsTheDefaultLocaleOfTheTranslator(): void
    {
        $holder = $this->holder(['default_locale' => 'sk', 'translator' => ['enabled' => true]]);

        self::assertSame('sk', $holder->currentLocale->get());
    }

    public function testFollowsTheTranslatorWhenItsLocaleChanges(): void
    {
        $kernel = $this->bootKernel([], ['translator' => ['enabled' => true]], self::registerHolder(...));
        $holder = $kernel->getContainer()->get(FeaturesHolder::class);
        self::assertInstanceOf(FeaturesHolder::class, $holder);
        $translator = $kernel->getContainer()->get('translator');
        self::assertInstanceOf(Translator::class, $translator);

        $translator->setLocale('sk_SK');

        self::assertSame('sk_SK', $holder->currentLocale->get());
    }

    public function testWithoutATranslatorTheRequestLocaleIsUsed(): void
    {
        $stack = new RequestStack();
        $request = new Request();
        $request->setLocale('sk');
        $stack->push($request);

        self::assertSame('sk', (new CurrentLocale(null, $stack))->get());
        self::assertSame('en', (new CurrentLocale(null, new RequestStack()))->get());
        self::assertSame('en', (new CurrentLocale())->get());
    }

    /** @param array<string, mixed> $framework */
    private function holder(array $framework = []): FeaturesHolder
    {
        $holder = $this->bootKernel([], $framework, self::registerHolder(...))->getContainer()->get(FeaturesHolder::class);
        self::assertInstanceOf(FeaturesHolder::class, $holder);

        return $holder;
    }

    private static function registerHolder(ContainerBuilder $container): void
    {
        $container->register(FeaturesHolder::class)->setAutowired(true)->setPublic(true);
    }
}
