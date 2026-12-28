<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Render;

use Martive\EInvoice\Model\Invoice;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Render\HtmlRenderer;
use Martive\EInvoice\Render\UnknownLocaleException;
use Martive\EInvoice\Validation\ValidationReport;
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

    private const GERMAN_APP = ['default_locale' => 'de', 'translator' => ['enabled' => true]];

    private const ENGLISH_FINDING = 'The invoice total with VAT (BT-112) is 865.51';

    /** BR-CO-15 in the library's own German. */
    private const GERMAN_FINDING = 'Der Rechnungsgesamtbetrag einschließlich Umsatzsteuer (BT-112) stimmt nicht: im Dokument 865.51';

    /** BR-CO-15 in the application's catalogue (tests/Fixtures/messages/de.php). */
    private const GERMAN_APP_FINDING = 'Der Gesamtbetrag mit Umsatzsteuer (BT-112) ist 865.51, erwartet 865.50.';

    private const DANISH_FINDING = 'Fakturabeløbet med moms (BT-112) er 865.51';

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

    public function testAGermanViewShowsTheFindingsInGerman(): void
    {
        $renderers = $this->features([], self::GERMAN_APP)->htmlRenderers;
        [$invoice, $report] = self::wrongTotal();

        $html = $renderers->create()->renderFragment($invoice, $report);

        self::assertSame(HtmlRenderer::forLocale('de')->renderFragment($invoice, $report), $html);
        self::assertStringContainsString('lang="de"', $html);
        self::assertStringContainsString('Prüfung', $html);
        self::assertStringContainsString(self::GERMAN_FINDING, $html);
        self::assertStringNotContainsString(self::ENGLISH_FINDING, $html);
    }

    public function testADanishViewNeedsNoCatalogueOfYourOwn(): void
    {
        [$invoice, $report] = self::wrongTotal();

        $html = $this->features()->htmlRenderers->create('da')->renderFragment($invoice, $report);

        self::assertStringContainsString(self::DANISH_FINDING, $html);
        self::assertStringNotContainsString(self::ENGLISH_FINDING, $html);
    }

    public function testTheViewUsesTheApplicationsCatalogues(): void
    {
        $renderers = $this->features(['messages' => ['catalogue_dirs' => [__DIR__ . '/../Fixtures/messages']]], self::GERMAN_APP)->htmlRenderers;
        [$invoice, $report] = self::wrongTotal();

        $html = $renderers->create()->renderFragment($invoice, $report);

        self::assertStringContainsString(self::GERMAN_APP_FINDING, $html);
        self::assertStringNotContainsString(self::GERMAN_FINDING, $html);
    }

    public function testFindingsWithoutATranslationStayEnglish(): void
    {
        [$invoice, $report] = self::wrongTotal();

        $html = $this->features()->htmlRenderers->create('fr')->renderFragment($invoice, $report);

        self::assertStringContainsString(self::ENGLISH_FINDING, $html);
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

    public function testALabelFileWithCodeIsRefusedAndNeverRun(): void
    {
        $dir = \sys_get_temp_dir() . '/einvoice-labels-' . \bin2hex(\random_bytes(4));
        \mkdir($dir);
        \file_put_contents($dir . '/fr.php', "<?php \\touch(__DIR__ . '/ran'); return ['@lang' => 'fr'];");
        $renderers = $this->features(['html' => ['labels_dir' => $dir]])->htmlRenderers;
        $refused = false;
        try {
            $renderers->create('fr');
        } catch (UnknownLocaleException) {
            $refused = true;
        } finally {
            $ran = \is_file($dir . '/ran');
            $files = \glob($dir . '/*');
            foreach ($files === false ? [] : $files as $file) {
                \unlink($file);
            }
            \rmdir($dir);
        }

        self::assertTrue($refused, 'A label file with code is refused.');
        self::assertFalse($ran, 'A label file with code is never run.');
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

    public function testTwigFunctionShowsTheFindingsInTheGivenLocale(): void
    {
        [$invoice, $report] = self::wrongTotal();

        $html = $this->twig()->createTemplate('{{ einvoice_html(invoice, report, "de") }}')->render(['invoice' => $invoice, 'report' => $report]);

        self::assertSame(HtmlRenderer::forLocale('de')->renderFragment($invoice, $report), $html);
        self::assertStringContainsString(self::GERMAN_FINDING, $html);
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

    /** @return array{Invoice, ValidationReport} an invoice that breaks BR-CO-15, and its report */
    private static function wrongTotal(): array
    {
        $invoice = (new InvoiceReader())->read((string) \file_get_contents(__DIR__ . '/../Fixtures/invoice-wrong-total.xml'))->invoice;
        $report = Validator::default()->validate($invoice);
        self::assertTrue($report->hasRule('BR-CO-15'));

        return [$invoice, $report];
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
