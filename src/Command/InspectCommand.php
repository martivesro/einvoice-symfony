<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Command;

use Martive\EInvoice\Exception\EInvoiceException;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Reader\ReadResult;
use Martive\EInvoice\Validation\Finding;
use Martive\EInvoice\Validation\Messages\MessageTranslator;
use Martive\EInvoice\Validation\Severity;
use Martive\EInvoice\Validation\ValidationReport;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoiceBundle\Locale\CurrentLocale;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Prints what the reader makes of a file, and with --validate what the
 * validator finds: a quick way to check a received invoice, or a bug
 * report, without writing code. --format=json gives the same as JSON for
 * scripts.
 *
 * Findings are printed in the current locale (the translator's, which in a
 * console command is framework.default_locale), or in the one --locale
 * names; English where there is no translation.
 *
 * Exit code 1 when the file cannot be read, or with --validate when any
 * finding is fatal. Warnings alone do not fail.
 *
 * Extends Command with execute() rather than being an invokable command,
 * because invokable commands only exist from symfony/console 7.3.
 */
#[AsCommand(name: 'einvoice:inspect', description: 'Read an e-invoice file and print a short summary')]
final class InspectCommand extends Command
{
    private const FORMATS = ['text', 'json'];

    public function __construct(
        private readonly InvoiceReader $reader,
        private readonly Validator $validator,
        /** Translates finding messages; they stay English when null. */
        private readonly ?MessageTranslator $messages = null,
        private readonly ?CurrentLocale $currentLocale = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path to an e-invoice: UBL, CII, ISDOC, ISDOCX, or a PDF with an embedded invoice')
            ->addOption('validate', null, InputOption::VALUE_NONE, 'Also validate the invoice and list the findings; fails when any is fatal')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text')
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Language of the finding messages, e.g. "sk" or "en"; default: the application\'s locale');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = $input->getArgument('file');
        $format = $input->getOption('format');
        if (!\is_string($file) || !\is_string($format) || !\in_array($format, self::FORMATS, true)) {
            $io->error(\sprintf('The format must be one of: %s.', \implode(', ', self::FORMATS)));

            return Command::INVALID;
        }
        $locale = $input->getOption('locale');
        // Wider than the core's Catalogue::isLocale() (one subtag at most) on
        // purpose: Symfony locales such as "sr_Latn_RS" are accepted, and
        // MessageTranslator falls back from them to their language.
        if ($locale !== null && (!\is_string($locale) || \preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/', $locale) !== 1)) {
            $io->error('The locale must be a language code such as "en", "sk" or "sk_SK".');

            return Command::INVALID;
        }
        $locale ??= $this->currentLocale?->get() ?? CurrentLocale::FALLBACK;
        $json = $format === 'json';

        $bytes = \is_file($file) && \is_readable($file) ? \file_get_contents($file) : false;
        if ($bytes === false) {
            return $this->fail($io, $output, $json, \sprintf('Cannot read file "%s".', $file));
        }

        try {
            $result = $this->reader->read($bytes);
        } catch (EInvoiceException $e) {
            // The library's messages are written for people; a stack trace
            // would only bury them.
            return $this->fail($io, $output, $json, $e->getMessage());
        }

        $report = $input->getOption('validate') === true ? $this->validator->validate($result->invoice) : null;

        if ($json) {
            $output->writeln(self::json($this->summary($result, $report, $locale)), OutputInterface::OUTPUT_RAW);
        } else {
            $this->printSummary($io, $result);
            if ($report !== null) {
                $this->printReport($io, $report, $locale);
            }
        }

        return $report === null || $report->isValid() ? Command::SUCCESS : Command::FAILURE;
    }

    private function printSummary(SymfonyStyle $io, ReadResult $result): void
    {
        $invoice = $result->invoice;
        $totals = $invoice->totals;

        $rows = [['Format' => $result->format->value]];
        if ($result->container !== null) {
            $rows[] = ['Container' => $result->container->value . ($result->containerEntry === null ? '' : ' (' . $result->containerEntry . ')')];
        }
        $io->definitionList(
            ...$rows,
            ...[
                ['Number' => $invoice->number ?? '-'],
                ['Type code' => $invoice->typeCode ?? '-'],
                ['Issue date' => $invoice->issueDate?->format('Y-m-d') ?? '-'],
                ['Due date' => $invoice->effectiveDueDate()?->format('Y-m-d') ?? '-'],
                ['Seller' => $invoice->seller->displayName() ?? '-'],
                ['Buyer' => $invoice->buyer->displayName() ?? '-'],
                ['Currency' => $invoice->currency ?? '-'],
                ['Total without VAT' => self::amount($totals->taxExclusive) ?? '-'],
                ['VAT' => self::amount($totals->taxAmount) ?? '-'],
                ['Total with VAT' => self::amount($totals->taxInclusive) ?? '-'],
                ['Amount due' => self::amount($totals->payable) ?? '-'],
                ['Lines' => (string) \count($invoice->lines)],
                ['Attachments' => (string) \count($invoice->attachments)],
            ],
        );
    }

    private function printReport(SymfonyStyle $io, ValidationReport $report, string $locale): void
    {
        if (\count($report) === 0) {
            $io->success('No findings.');

            return;
        }
        foreach ([Severity::Fatal, Severity::Warning] as $severity) {
            $findings = $severity === Severity::Fatal ? $report->fatals() : $report->warnings();
            if ($findings === []) {
                continue;
            }
            $io->section(\sprintf('%s (%d)', $severity === Severity::Fatal ? 'Fatal' : 'Warnings', \count($findings)));
            $io->listing(\array_map(fn(Finding $finding): string => $this->messages?->describe($finding, $locale) ?? (string) $finding, $findings));
        }
        if ($report->isValid()) {
            $io->success('Valid: no fatal findings.');
        } else {
            $io->error(\sprintf('Invalid: %d fatal finding(s).', \count($report->fatals())));
        }
    }

    /** @return array<string, mixed> */
    private function summary(ReadResult $result, ?ValidationReport $report, string $locale): array
    {
        $invoice = $result->invoice;
        $totals = $invoice->totals;
        $summary = [
            'format' => $result->format->value,
            'container' => $result->container?->value,
            'container_entry' => $result->containerEntry,
            'number' => $invoice->number,
            'type_code' => $invoice->typeCode,
            'credit_note' => $invoice->isCreditNote,
            'issue_date' => $invoice->issueDate?->format('Y-m-d'),
            'due_date' => $invoice->effectiveDueDate()?->format('Y-m-d'),
            'seller' => $invoice->seller->displayName(),
            'buyer' => $invoice->buyer->displayName(),
            'currency' => $invoice->currency,
            // Strings, exact as in the document; a JSON number could be read as a float.
            'totals' => [
                'tax_exclusive' => self::amount($totals->taxExclusive),
                'tax_amount' => self::amount($totals->taxAmount),
                'tax_inclusive' => self::amount($totals->taxInclusive),
                'payable' => self::amount($totals->payable),
            ],
            'lines' => \count($invoice->lines),
            'attachments' => \count($invoice->attachments),
        ];
        if ($report !== null) {
            $summary['validation'] = [
                'valid' => $report->isValid(),
                'fatal_count' => \count($report->fatals()),
                'warning_count' => \count($report->warnings()),
                'findings' => \array_map(fn(Finding $finding): array => [
                    'rule_id' => $finding->ruleId,
                    'severity' => $finding->severity->value,
                    'message' => $this->messages?->translate($finding, $locale) ?? $finding->message,
                    'term' => $finding->term,
                    'location' => $this->messages === null ? $finding->location : $this->messages->translateLocation($finding->location, $locale),
                    // The key of the message in the library's catalogues, for translating it yourself; null for a finding without one.
                    'message_key' => $finding->messageKey,
                ], $report->findings),
            ];
        }

        return $summary;
    }

    private function fail(SymfonyStyle $io, OutputInterface $output, bool $json, string $message): int
    {
        if ($json) {
            $output->writeln(self::json(['error' => $message]), OutputInterface::OUTPUT_RAW);
        } else {
            $io->error($message);
        }

        return Command::FAILURE;
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        return \json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);
    }

    /** Amounts are BigDecimal, whose string form is exact (never a float). */
    private static function amount(?\Stringable $amount): ?string
    {
        return $amount === null ? null : (string) $amount;
    }
}
