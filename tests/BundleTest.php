<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests;

use Martive\EInvoice\Country\CountryProfiles;
use Martive\EInvoice\Country\Sk\Sapi\SapiClient;
use Martive\EInvoice\Exception\UnsafeXmlException;
use Martive\EInvoice\Format;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoice\Writer\InvoiceWriter;
use Martive\EInvoiceBundle\Sapi\SapiClientFactory;
use Martive\EInvoiceBundle\Tests\App\FactoryHolder;
use Martive\EInvoiceBundle\Tests\App\ReaderHolder;
use Martive\EInvoiceBundle\Tests\App\ServicesHolder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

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

    public function testEveryServiceIsPrivateAndAutowirable(): void
    {
        $container = $this->bootKernel(configure: static function (ContainerBuilder $container): void {
            $container->register(ServicesHolder::class)->setAutowired(true)->setPublic(true);
            $container->register(FactoryHolder::class)->setAutowired(true)->setPublic(true);
        })->getContainer();

        foreach ([InvoiceReader::class, Validator::class, CountryProfiles::class, InvoiceWriter::class, SapiClientFactory::class, SapiClient::class] as $id) {
            self::assertFalse($container->has($id), $id . ' is private.');
        }
        self::assertInstanceOf(ServicesHolder::class, $container->get(ServicesHolder::class));
        self::assertInstanceOf(FactoryHolder::class, $container->get(FactoryHolder::class));
    }

    public function testTheContainerLimitIsHonoured(): void
    {
        $holder = $this->bootKernel(['max_container_bytes' => 1024])->getContainer()->get(ReaderHolder::class);
        self::assertInstanceOf(ReaderHolder::class, $holder);

        $this->expectException(UnsafeXmlException::class);
        $holder->reader->read("%PDF-1.7\n" . \str_repeat('x', 2048));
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
