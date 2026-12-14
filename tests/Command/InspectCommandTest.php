<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Command;

use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class InspectCommandTest extends BundleTestCase
{
    public function testPrintsASummaryOfAnInvoice(): void
    {
        $tester = $this->tester();

        $tester->execute(['file' => __DIR__ . '/../Fixtures/invoice.xml']);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        foreach ([
            'ubl_invoice',
            'FV-2026/000123',
            '380',
            '2027-01-15',
            '2027-01-29',
            'Vzorový dodávateľ s.r.o.',
            'Vzorový odberateľ a.s.',
            'EUR',
            '730.00',
            '135.50',
            '865.50',
            '765.50',
        ] as $expected) {
            self::assertStringContainsString($expected, $display);
        }
        self::assertMatchesRegularExpression('/Lines\s+2\b/', $display);
        self::assertMatchesRegularExpression('/Attachments\s+1\b/', $display);
    }

    public function testFailsWithoutAStackTraceOnXmlThatIsNotAnInvoice(): void
    {
        $file = \tempnam(\sys_get_temp_dir(), 'einvoice');
        self::assertIsString($file);
        \file_put_contents($file, '<Order xmlns="urn:oasis:names:specification:ubl:schema:xsd:Order-2"/>');
        $tester = $this->tester();

        try {
            $status = $tester->execute(['file' => $file]);
        } finally {
            \unlink($file);
        }

        self::assertSame(Command::FAILURE, $status);
        $display = self::unwrapped($tester);
        self::assertStringContainsString('Order is not a supported invoice', $display);
        self::assertStringNotContainsString('Exception', $display);
    }

    public function testFailsOnAMissingFile(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['file' => __DIR__ . '/does-not-exist.xml']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Cannot read file', self::unwrapped($tester));
    }

    /** SymfonyStyle wraps long messages to the terminal width. */
    private static function unwrapped(CommandTester $tester): string
    {
        return (string) \preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /** Through the kernel's console application, so the test also proves the command is registered. */
    private function tester(): CommandTester
    {
        $application = new Application($this->bootKernel());

        return new CommandTester($application->find('einvoice:inspect'));
    }
}
