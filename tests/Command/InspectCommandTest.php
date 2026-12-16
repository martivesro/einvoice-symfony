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

    public function testTheDefaultOutputDoesNotValidate(): void
    {
        $tester = $this->tester();

        $tester->execute(['file' => self::fixture('invoice-wrong-total.xml')]);

        $tester->assertCommandIsSuccessful();
        self::assertStringNotContainsString('BR-CO-15', $tester->getDisplay());
    }

    public function testReadsCiiAndIsdoc(): void
    {
        $tester = $this->tester();

        $tester->execute(['file' => self::fixture('invoice-cii.xml')]);
        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/Format\s+cii\b/', $tester->getDisplay());

        $tester->execute(['file' => self::fixture('invoice.isdoc')]);
        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/Format\s+isdoc\b/', $tester->getDisplay());
    }

    public function testValidateOnAValidInvoiceSucceeds(): void
    {
        $tester = $this->tester();

        $tester->execute(['file' => self::fixture('invoice.xml'), '--validate' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('No findings.', $tester->getDisplay());
    }

    public function testValidateListsFatalFindingsAndFails(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['file' => self::fixture('invoice-wrong-total.xml'), '--validate' => true]);

        self::assertSame(Command::FAILURE, $status);
        $display = self::unwrapped($tester);
        self::assertStringContainsString('Fatal (2)', $display);
        self::assertStringContainsString('[BR-CO-15] The invoice total with VAT (BT-112) is 865.51', $display);
        self::assertStringContainsString('[BR-CO-16]', $display);
        self::assertStringContainsString('Invalid: 2 fatal finding(s).', $display);
        self::assertStringNotContainsString('Warnings (', $display);
    }

    public function testWarningsAloneDoNotFail(): void
    {
        $tester = $this->tester(['validation' => ['sanity_rules' => true]]);

        $tester->execute(['file' => self::fixture('invoice.xml'), '--validate' => true]);

        $tester->assertCommandIsSuccessful();
        $display = self::unwrapped($tester);
        self::assertMatchesRegularExpression('/Warnings \(\d+\)/', $display);
        self::assertStringContainsString('[MRT-003] payment means #1:', $display);
        self::assertStringContainsString('Valid: no fatal findings.', $display);
        self::assertStringNotContainsString('Fatal (', $display);
    }

    public function testJsonSummary(): void
    {
        $tester = $this->tester();

        $tester->execute(['file' => self::fixture('invoice.xml'), '--format' => 'json']);

        $tester->assertCommandIsSuccessful();
        self::assertSame([
            'format' => 'ubl_invoice',
            'container' => null,
            'container_entry' => null,
            'number' => 'FV-2026/000123',
            'type_code' => '380',
            'credit_note' => false,
            'issue_date' => '2027-01-15',
            'due_date' => '2027-01-29',
            'seller' => 'Vzorový dodávateľ s.r.o.',
            'buyer' => 'Vzorový odberateľ a.s.',
            'currency' => 'EUR',
            'totals' => [
                'tax_exclusive' => '730.00',
                'tax_amount' => '135.50',
                'tax_inclusive' => '865.50',
                'payable' => '765.50',
            ],
            'lines' => 2,
            'attachments' => 1,
        ], self::decode($tester));
    }

    public function testJsonWithValidationAndExitCode(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['file' => self::fixture('invoice-wrong-total.xml'), '--format' => 'json', '--validate' => true]);

        self::assertSame(Command::FAILURE, $status);
        $validation = self::decode($tester)['validation'] ?? null;
        self::assertIsArray($validation);
        self::assertFalse($validation['valid']);
        self::assertSame(2, $validation['fatal_count']);
        self::assertSame(0, $validation['warning_count']);
        self::assertIsArray($validation['findings']);
        // The order of findings is the core's business, not this bundle's.
        self::assertContains([
            'rule_id' => 'BR-CO-15',
            'severity' => 'fatal',
            'message' => 'The invoice total with VAT (BT-112) is 865.51, but total without VAT (BT-109) 730.00 + VAT (BT-110) 135.50 = 865.50.',
            'term' => 'BT-112',
            'location' => null,
            'message_key' => 'BR-CO-15',
        ], $validation['findings']);
    }

    public function testJsonOnAValidInvoiceSucceeds(): void
    {
        $tester = $this->tester();

        $tester->execute(['file' => self::fixture('invoice.xml'), '--format' => 'json', '--validate' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertSame(['valid' => true, 'fatal_count' => 0, 'warning_count' => 0, 'findings' => []], self::decode($tester)['validation'] ?? null);
    }

    public function testJsonErrors(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['file' => __DIR__ . '/does-not-exist.xml', '--format' => 'json']);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame(['error' => 'Cannot read file "' . __DIR__ . '/does-not-exist.xml".'], self::decode($tester));
    }

    public function testRejectsAnUnknownFormat(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['file' => self::fixture('invoice.xml'), '--format' => 'xml']);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString('The format must be one of: text, json.', self::unwrapped($tester));
    }

    /** @return array<array-key, mixed> */
    private static function decode(CommandTester $tester): array
    {
        $decoded = \json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private static function fixture(string $name): string
    {
        return __DIR__ . '/../Fixtures/' . $name;
    }

    /** SymfonyStyle wraps long messages to the terminal width. */
    private static function unwrapped(CommandTester $tester): string
    {
        return (string) \preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /** Through the kernel's console application, so the test also proves the command is registered. */
    /** @param array<string, mixed> $config */
    private function tester(array $config = []): CommandTester
    {
        $application = new Application($this->bootKernel($config));

        return new CommandTester($application->find('einvoice:inspect'));
    }
}
