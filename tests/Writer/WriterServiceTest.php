<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Writer;

use Martive\EInvoice\Format;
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
