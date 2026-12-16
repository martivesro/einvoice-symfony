<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Writer;

use Martive\EInvoice\Exception\UnsupportedPdfException;
use Martive\EInvoice\Format;
use Martive\EInvoice\Reader\Container;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Writer\Cii\CiiGuideline;
use Martive\EInvoice\Writer\Pdf\FacturXWriter;
use Martive\EInvoiceBundle\Tests\App\FeaturesHolder;
use Martive\EInvoiceBundle\Tests\App\ServicesHolder;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class WriterServiceTest extends BundleTestCase
{
    public function testWritesWhatTheReaderReadsBack(): void
    {
        $services = $this->services();
        $original = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        $xml = $services->writer->write($original);
        $again = $services->reader->read($xml);

        self::assertSame(Format::UblInvoice, $again->format);
        self::assertSame($original->number, $again->invoice->number);
        self::assertSame((string) $original->totals->payable, (string) $again->invoice->totals->payable);
        self::assertSame($original->attachments[0]->content(), $again->invoice->attachments[0]->content());
        // The fixture wraps its base64 attachment over two lines, the writer
        // does not; from then on read -> write -> read is stable.
        self::assertEquals($again->invoice, $services->reader->read($services->writer->write($again->invoice))->invoice);
        self::assertStringNotContainsString("\n  <cbc:", $xml, 'Not indented by default.');
    }

    public function testConvertsACiiInvoiceToUbl(): void
    {
        $services = $this->services();
        $cii = $services->reader->read(self::fixture('invoice-cii.xml'));
        self::assertSame(Format::Cii, $cii->format);

        $ubl = $services->reader->read($services->writer->write($cii->invoice));

        self::assertSame(Format::UblInvoice, $ubl->format);
        self::assertSame($cii->invoice->number, $ubl->invoice->number);
        self::assertSame((string) $cii->invoice->totals->payable, (string) $ubl->invoice->totals->payable);
    }

    public function testWritesACreditNoteAsACreditNote(): void
    {
        $services = $this->services();
        $creditNote = $services->reader->read(self::fixture('credit-note.xml'))->invoice;

        $again = $services->reader->read($services->writer->write($creditNote));

        self::assertSame(Format::UblCreditNote, $again->format);
        self::assertTrue($again->invoice->isCreditNote);
        self::assertSame($creditNote->number, $again->invoice->number);
    }

    public function testPrettyPrintIsConfigurable(): void
    {
        $services = $this->services(['writer' => ['pretty_print' => true]]);
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        $xml = $services->writer->write($invoice);

        self::assertStringContainsString("\n  <cbc:", $xml);
        self::assertSame($invoice->number, $services->reader->read($xml)->invoice->number);
    }

    public function testWritesCii(): void
    {
        $services = $this->services();
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        $xml = $services->writer->write($invoice, Format::Cii);
        $again = $services->reader->read($xml);

        self::assertSame(Format::Cii, $again->format);
        self::assertSame($invoice->number, $again->invoice->number);
        self::assertSame((string) $invoice->totals->payable, (string) $again->invoice->totals->payable);
        self::assertSame($invoice->customizationId, $again->invoice->customizationId, 'The invoice\'s own specification identifier by default.');
    }

    public function testTheCiiGuidelineIdIsConfigurable(): void
    {
        $services = $this->services(['writer' => ['cii_guideline_id' => CiiGuideline::EN16931, 'pretty_print' => true]]);
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;
        self::assertNotSame(CiiGuideline::EN16931, $invoice->customizationId);

        $xml = $services->writer->write($invoice, Format::Cii);

        self::assertSame(CiiGuideline::EN16931, $services->reader->read($xml)->invoice->customizationId);
        self::assertStringContainsString("\n  <rsm:", $xml, 'Pretty-printed as configured.');
        // UBL keeps the invoice's own.
        self::assertSame($invoice->customizationId, $services->reader->read($services->writer->write($invoice))->invoice->customizationId);
    }

    public function testTheFacturXWriterRefusesAPdfThatIsNotPdfAByDefault(): void
    {
        $features = $this->features();
        $invoice = (new InvoiceReader())->read(self::fixture('invoice.xml'))->invoice;

        $this->expectException(UnsupportedPdfException::class);
        $features->facturX->fromInvoice(self::minimalPdf(), $invoice);
    }

    public function testTheFacturXWriterCanBeAllowedToWriteANonPdfAHybrid(): void
    {
        $features = $this->features(['facturx' => ['allow_non_pdf_a' => true]]);
        $reader = new InvoiceReader();
        $invoice = $reader->read(self::fixture('invoice.xml'))->invoice;

        $hybrid = $features->facturX->fromInvoice(self::minimalPdf(), $invoice);
        $again = $reader->read($hybrid->bytes);

        self::assertNull($hybrid->pdfA);
        self::assertSame(Container::Pdf, $again->container);
        self::assertSame(FacturXWriter::FILE_NAME, $again->containerEntry);
        self::assertSame($invoice->number, $again->invoice->number);
    }

    /** @param array<string, mixed> $config */
    private function features(array $config = []): FeaturesHolder
    {
        $holder = $this->bootKernel($config, configure: static function (ContainerBuilder $container): void {
            $container->register(FeaturesHolder::class)->setAutowired(true)->setPublic(true);
        }, variant: 'features')->getContainer()->get(FeaturesHolder::class);
        self::assertInstanceOf(FeaturesHolder::class, $holder);

        return $holder;
    }

    /** One empty page, no PDF/A metadata. */
    private static function minimalPdf(): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>',
        ];
        $pdf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = \strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = \strlen($pdf);
        $pdf .= "xref\n0 " . (\count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= \sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (\count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    /** @param array<string, mixed> $config */
    private function services(array $config = []): ServicesHolder
    {
        $holder = $this->bootKernel($config, configure: static function (ContainerBuilder $container): void {
            $container->register(ServicesHolder::class)->setAutowired(true)->setPublic(true);
        })->getContainer()->get(ServicesHolder::class);
        self::assertInstanceOf(ServicesHolder::class, $holder);

        return $holder;
    }

    private static function fixture(string $name): string
    {
        return (string) \file_get_contents(__DIR__ . '/../Fixtures/' . $name);
    }
}
