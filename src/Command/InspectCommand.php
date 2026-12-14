<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Command;

use Martive\EInvoice\Exception\EInvoiceException;
use Martive\EInvoice\Reader\InvoiceReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Prints what the reader makes of a file: a quick way to check a received
 * invoice, or a bug report, without writing code.
 *
 * Extends Command with execute() rather than being an invokable command,
 * because invokable commands only exist from symfony/console 7.3.
 */
#[AsCommand(name: 'einvoice:inspect', description: 'Read an e-invoice file and print a short summary')]
final class InspectCommand extends Command
{
    public function __construct(
        private readonly InvoiceReader $reader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'Path to a UBL invoice or credit note');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = $input->getArgument('file');
        \assert(\is_string($file));

        if (!\is_file($file) || !\is_readable($file)) {
            $io->error(\sprintf('Cannot read file "%s".', $file));

            return Command::FAILURE;
        }
        $bytes = \file_get_contents($file);
        if ($bytes === false) {
            $io->error(\sprintf('Cannot read file "%s".', $file));

            return Command::FAILURE;
        }

        try {
            $result = $this->reader->read($bytes);
        } catch (EInvoiceException $e) {
            // The library's messages are written for people; a stack trace
            // would only bury them.
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $invoice = $result->invoice;
        $totals = $invoice->totals;

        $io->definitionList(
            ['Format' => $result->format->value],
            ['Number' => $invoice->number ?? '-'],
            ['Type code' => $invoice->typeCode ?? '-'],
            ['Issue date' => $invoice->issueDate?->format('Y-m-d') ?? '-'],
            ['Due date' => $invoice->effectiveDueDate()?->format('Y-m-d') ?? '-'],
            ['Seller' => $invoice->seller->displayName() ?? '-'],
            ['Buyer' => $invoice->buyer->displayName() ?? '-'],
            ['Currency' => $invoice->currency ?? '-'],
            ['Total without VAT' => self::amount($totals->taxExclusive)],
            ['VAT' => self::amount($totals->taxAmount)],
            ['Total with VAT' => self::amount($totals->taxInclusive)],
            ['Amount due' => self::amount($totals->payable)],
            ['Lines' => (string) \count($invoice->lines)],
            ['Attachments' => (string) \count($invoice->attachments)],
        );

        return Command::SUCCESS;
    }

    /** Amounts are BigDecimal, whose string form is exact (never a float). */
    private static function amount(?\Stringable $amount): string
    {
        return $amount === null ? '-' : (string) $amount;
    }
}
