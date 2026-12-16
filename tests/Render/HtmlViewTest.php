<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Render;

use Martive\EInvoice\Model\Invoice;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Render\HtmlRenderer;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoiceBundle\Tests\App\FeaturesHolder;
use Martive\EInvoiceBundle\Tests\App\TwigHolder;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Twig\Environment;

final class HtmlViewTest extends BundleTestCase
{
    private const SLOVAK_APP = ['default_locale' => 'sk', 'translator' => ['enabled' => true]];

    public function testTheRendererSpeaksTheCurrentLocale(): void
    {
        $renderers = $this->features([], self::SLOVAK_APP)->htmlRenderers;
        $invoice = self::invoice();

        self::assertSame(HtmlRenderer::forLocale('sk')->renderFragment($invoice), $renderers->create()->renderFragment($invoice));
        self::assertSame(HtmlRenderer::forLocale('en')->renderFragment($invoice), $renderers->create('en')->renderFragment($invoice));
    }

    public function testIsEnglishByDefault(): void
    {
        $invoice = self::invoice();

        self::assertSame((new HtmlRenderer())->render($invoice), $this->features()->htmlRenderers->create()->render($invoice));
    }

    public function testALocaleWithoutLabelsFallsBackToEnglish(): void
    {
        $renderers = $this->features()->htmlRenderers;
        $invoice = self::invoice();
        $english = (new HtmlRenderer())->renderFragment($invoice);

        self::assertSame($english, $renderers->create('fr')->renderFragment($invoice));
        self::assertSame($english, $renderers->create('not a locale')->renderFragment($invoice));
        self::assertSame(HtmlRenderer::forLocale('sk')->renderFragment($invoice), $renderers->create('sk_SK')->renderFragment($invoice));
    }

    public function testLabelsOfYourOwnAreSearchedFirst(): void
    {
        $dir = \sys_get_temp_dir() . '/einvoice-labels-' . \bin2hex(\random_bytes(4));
        \mkdir($dir);
        \file_put_contents($dir . '/fr.php', "<?php return ['@lang' => 'fr', 'footer' => 'Vue de la facture électronique'];");
        try {
            $html = $this->features(['html' => ['labels_dir' => $dir]])->htmlRenderers->create('fr')->renderFragment(self::invoice());
        } finally {
            \unlink($dir . '/fr.php');
            \rmdir($dir);
        }

        self::assertStringContainsString('Vue de la facture électronique', $html);
        self::assertStringContainsString('lang="fr"', $html);
    }

    public function testTwigFunctionGivesTheFragmentEscapedOnce(): void
    {
        $twig = $this->twig();
        $invoice = self::invoice('Vzorový <script>alert(1)</script> & syn s.r.o.');

        $html = $twig->createTemplate('<main>{{ einvoice_html(invoice) }}</main>')->render(['invoice' => $invoice]);

        self::assertSame('<main>' . (new HtmlRenderer())->renderFragment($invoice) . '</main>', $html);
        self::assertStringContainsString('Vzorový &lt;script&gt;alert(1)&lt;/script&gt; &amp; syn s.r.o.', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('&amp;lt;', $html, 'Not escaped twice.');
    }

    public function testTwigFunctionTakesAReportAndALocale(): void
    {
        $twig = $this->twig();
        $invoice = self::invoice();
        $report = Validator::default()->validate($invoice);

        $html = $twig->createTemplate('{{ einvoice_html(invoice, report, "sk") }}')->render(['invoice' => $invoice, 'report' => $report]);

        self::assertSame(HtmlRenderer::forLocale('sk')->renderFragment($invoice, $report), $html);
    }

    public function testTwigStylesheetIsTheLibrarysCss(): void
    {
        $css = $this->twig()->createTemplate('<style>{{ einvoice_stylesheet() }}</style>')->render();

        self::assertSame('<style>' . HtmlRenderer::stylesheet() . '</style>', $css);
    }

    private function twig(): Environment
    {
        $holder = $this->bootKernel([], configure: static function (ContainerBuilder $container): void {
            $container->register(TwigHolder::class)->setAutowired(true)->setPublic(true);
        }, extraBundles: [TwigBundle::class])->getContainer()->get(TwigHolder::class);
        self::assertInstanceOf(TwigHolder::class, $holder);

        return $holder->twig;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $framework
     */
    private function features(array $config = [], array $framework = []): FeaturesHolder
    {
        $holder = $this->bootKernel($config, $framework, static function (ContainerBuilder $container): void {
            $container->register(FeaturesHolder::class)->setAutowired(true)->setPublic(true);
        })->getContainer()->get(FeaturesHolder::class);
        self::assertInstanceOf(FeaturesHolder::class, $holder);

        return $holder;
    }

    private static function invoice(?string $sellerName = null): Invoice
    {
        $xml = (string) \file_get_contents(__DIR__ . '/../Fixtures/invoice.xml');
        if ($sellerName !== null) {
            $xml = \str_replace('Vzorový dodávateľ s.r.o.', \htmlspecialchars($sellerName, \ENT_XML1), $xml);
        }

        return (new InvoiceReader())->read($xml)->invoice;
    }
}
