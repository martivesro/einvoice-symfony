<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Validator\Constraints;

use Martive\EInvoice\Exception\EInvoiceException;
use Martive\EInvoice\Exception\InvalidValueException;
use Martive\EInvoice\Exception\MalformedXmlException;
use Martive\EInvoice\Exception\UnsafeXmlException;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Validation\Messages\MessageTranslator;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoiceBundle\Locale\CurrentLocale;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Checks the EInvoice constraint with the bundle's InvoiceReader and
 * Validator services, so the constraint follows the bundle configuration
 * (size limits, sanity rules, custom rule sets and country profiles).
 *
 * Finding messages are given in the current locale (CurrentLocale) through
 * the bundle's MessageTranslator, in English where there is no translation.
 *
 * Violation messages never contain a file path or a library exception
 * message: an uploaded file's path is the server's temporary file.
 */
final class EInvoiceValidator extends ConstraintValidator
{
    public function __construct(
        private readonly InvoiceReader $reader,
        private readonly Validator $validator,
        /** Files larger than this are refused without reading them into memory: the larger of the reader's two limits. */
        private readonly int $maxFileBytes,
        /** Translates finding messages; they stay English when null. */
        private readonly ?MessageTranslator $messages = null,
        private readonly ?CurrentLocale $currentLocale = null,
    ) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof EInvoice) {
            throw new UnexpectedTypeException($constraint, EInvoice::class);
        }
        if ($value === null || $value === '') {
            return;
        }

        $bytes = match (true) {
            $value instanceof \SplFileInfo => $this->readFile($value, $constraint),
            \is_string($value) => $value,
            $value instanceof \Stringable => (string) $value,
            default => throw new UnexpectedValueException($value, 'string|\SplFileInfo'),
        };
        if ($bytes === null) {
            return;
        }

        try {
            $invoice = $this->reader->read($bytes)->invoice;
        } catch (EInvoiceException $e) {
            [$message, $code] = match (true) {
                $e instanceof UnsafeXmlException => [$constraint->unsafeMessage, EInvoice::UNSAFE_ERROR],
                $e instanceof MalformedXmlException => [$constraint->malformedMessage, EInvoice::MALFORMED_ERROR],
                $e instanceof InvalidValueException => [$constraint->invalidValueMessage, EInvoice::INVALID_VALUE_ERROR],
                // UnsupportedDocumentException, and anything a later library version adds.
                default => [$constraint->unsupportedMessage, EInvoice::UNSUPPORTED_ERROR],
            };
            $this->context->buildViolation($message)->setCode($code)->setCause($e)->addViolation();

            return;
        }

        if (!$constraint->validate) {
            return;
        }

        $fatals = $this->validator->validate($invoice)->fatals();
        $locale = $this->currentLocale?->get() ?? CurrentLocale::FALLBACK;
        foreach (\array_slice($fatals, 0, $constraint->maxFindings) as $finding) {
            $this->context->buildViolation($constraint->findingMessage)
                ->setParameter('{{ rule }}', $finding->ruleId)
                ->setParameter('{{ message }}', $this->messages?->translate($finding, $locale) ?? $finding->message)
                ->setParameter('{{ message_key }}', $finding->messageKey ?? '')
                ->setParameter('{{ term }}', $finding->term ?? '')
                ->setParameter('{{ location }}', ($this->messages === null ? $finding->location : $this->messages->translateLocation($finding->location, $locale)) ?? '')
                ->setCode(EInvoice::FATAL_FINDING_ERROR)
                ->setCause($finding)
                ->addViolation();
        }
        $more = \count($fatals) - $constraint->maxFindings;
        if ($more > 0) {
            $this->context->buildViolation($constraint->moreFindingsMessage)
                ->setParameter('{{ count }}', (string) $more)
                ->setPlural($more)
                ->setCode(EInvoice::MORE_FINDINGS_ERROR)
                ->addViolation();
        }
    }

    /** @return string|null the bytes, or null after adding a violation */
    private function readFile(\SplFileInfo $file, EInvoice $constraint): ?string
    {
        $path = $file->getPathname();
        if (!\is_file($path) || !\is_readable($path)) {
            $this->context->buildViolation($constraint->unreadableFileMessage)
                ->setCode(EInvoice::UNREADABLE_FILE_ERROR)
                ->addViolation();

            return null;
        }
        $size = \filesize($path);
        if ($size !== false && $size > $this->maxFileBytes) {
            $this->context->buildViolation($constraint->unsafeMessage)
                ->setCode(EInvoice::UNSAFE_ERROR)
                ->addViolation();

            return null;
        }
        $bytes = \file_get_contents($path);
        if ($bytes === false) {
            $this->context->buildViolation($constraint->unreadableFileMessage)
                ->setCode(EInvoice::UNREADABLE_FILE_ERROR)
                ->addViolation();

            return null;
        }

        return $bytes;
    }
}
