<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests;

use Martive\EInvoice\Exception\UnsafeXmlException;
use Martive\EInvoice\Format;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoiceBundle\Tests\App\ReaderHolder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

final class BundleTest extends BundleTestCase
{
    public function testTheReaderIsAPrivateServiceAutowiredIntoApplicationServices(): void
    {
        $container = $this->bootKernel()->getContainer();
        $holder = $container->get(ReaderHolder::class);

        self::assertFalse($container->has(InvoiceReader::class), 'The reader is private.');

        self::assertInstanceOf(ReaderHolder::class, $holder);
        $result = $holder->reader->read(self::invoice());
        self::assertSame(Format::UblInvoice, $result->format);
        self::assertSame('FV-2026/000123', $result->invoice->number);
    }

    public function testTheDefaultLimitAcceptsAnOrdinaryInvoice(): void
    {
        $holder = $this->bootKernel([])->getContainer()->get(ReaderHolder::class);
        self::assertInstanceOf(ReaderHolder::class, $holder);

        self::assertSame('FV-2026/000123', $holder->reader->read(self::invoice())->invoice->number);
    }

    public function testTheConfiguredLimitIsHonoured(): void
    {
        $holder = $this->bootKernel(['max_bytes' => 1024])->getContainer()->get(ReaderHolder::class);
        self::assertInstanceOf(ReaderHolder::class, $holder);

        $this->expectException(UnsafeXmlException::class);
        $this->expectExceptionMessage('larger than the limit of 1024 bytes');
        $holder->reader->read(self::invoice());
    }

    public function testALimitOfZeroIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->bootKernel(['max_bytes' => 0]);
    }

    private static function invoice(): string
    {
        return (string) \file_get_contents(__DIR__ . '/Fixtures/invoice.xml');
    }
}
