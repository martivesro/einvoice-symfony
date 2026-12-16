<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Validator\Constraints;

use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;

/**
 * The value must be an e-invoice the library can read: a string of bytes,
 * or a file (\SplFileInfo, so also Symfony's File and UploadedFile).
 *
 * With validate: true, the invoice must also pass the bundle's Validator
 * service: every fatal finding becomes one violation, up to maxFindings.
 * Warnings never cause a violation.
 *
 * null and the empty string are valid; combine with NotBlank or NotNull to
 * require a value.
 *
 *     #[EInvoice(validate: true)]
 *     public ?UploadedFile $invoice = null;
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class EInvoice extends Constraint
{
    /** The file does not exist or cannot be read. */
    public const UNREADABLE_FILE_ERROR = 'eea327cd-3d50-4d8a-8a3a-c3d3644daf94';

    /** UnsafeXmlException: refused as a possible attack, or larger than the configured limit. */
    public const UNSAFE_ERROR = '68713adc-7d63-411b-8a06-1b9896c10f31';

    /** MalformedXmlException: not well-formed XML. */
    public const MALFORMED_ERROR = '0559fd23-0195-4656-a7b1-d3b11ae34b99';

    /** UnsupportedDocumentException: readable, but not an invoice the library reads. */
    public const UNSUPPORTED_ERROR = '44364ce1-b8e0-409a-878f-ec9a58be8de8';

    /** InvalidValueException: an amount or date in the document cannot be read. */
    public const INVALID_VALUE_ERROR = '2f69f0f6-d6af-4fd9-9846-7843f5dd0934';

    /** A fatal validation finding (validate: true only). */
    public const FATAL_FINDING_ERROR = '3e1dbc2c-a646-4392-9052-53e31a9c9fa8';

    /** More fatal findings than maxFindings (validate: true only). */
    public const MORE_FINDINGS_ERROR = 'd4bb0efd-8cbe-44b9-9dac-e1b5851edea7';

    protected const ERROR_NAMES = [
        self::UNREADABLE_FILE_ERROR => 'UNREADABLE_FILE_ERROR',
        self::UNSAFE_ERROR => 'UNSAFE_ERROR',
        self::MALFORMED_ERROR => 'MALFORMED_ERROR',
        self::UNSUPPORTED_ERROR => 'UNSUPPORTED_ERROR',
        self::INVALID_VALUE_ERROR => 'INVALID_VALUE_ERROR',
        self::FATAL_FINDING_ERROR => 'FATAL_FINDING_ERROR',
        self::MORE_FINDINGS_ERROR => 'MORE_FINDINGS_ERROR',
    ];

    public bool $validate;

    public int $maxFindings;

    public string $unreadableFileMessage;

    public string $unsafeMessage;

    public string $malformedMessage;

    public string $unsupportedMessage;

    public string $invalidValueMessage;

    /**
     * Parameters: {{ rule }}, {{ message }} and {{ location }} (both in the
     * current locale, English where there is no translation), {{ term }},
     * {{ message_key }} (the key of the message in the library's catalogues,
     * empty for a finding without one).
     */
    public string $findingMessage;

    /** Parameter: {{ count }}, the fatal findings not reported one by one. */
    public string $moreFindingsMessage;

    /**
     * Named arguments only. Symfony 6.4 also accepts an options array in
     * the first parameter of Constraint; 8.0 removed it, so this constraint
     * does not take one, on any version.
     *
     * @param array<string>|null $groups
     */
    #[HasNamedArguments]
    public function __construct(
        bool $validate = false,
        int $maxFindings = 20,
        string $unreadableFileMessage = 'The file could not be read.',
        string $unsafeMessage = 'The file was refused: it is too large or could be an attack.',
        string $malformedMessage = 'The file is not well-formed XML, and not a PDF or ISDOCX holding an e-invoice.',
        string $unsupportedMessage = 'The file is not an e-invoice in a supported format.',
        string $invalidValueMessage = 'The e-invoice holds an amount or a date that cannot be read.',
        string $findingMessage = 'The e-invoice breaks rule {{ rule }}: {{ message }}',
        string $moreFindingsMessage = 'The e-invoice breaks {{ count }} more rules.',
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct(null, $groups, $payload);

        if ($maxFindings < 1) {
            throw new ConstraintDefinitionException(\sprintf('The "maxFindings" option of %s must be at least 1, %d given.', self::class, $maxFindings));
        }
        $this->validate = $validate;
        $this->maxFindings = $maxFindings;
        $this->unreadableFileMessage = $unreadableFileMessage;
        $this->unsafeMessage = $unsafeMessage;
        $this->malformedMessage = $malformedMessage;
        $this->unsupportedMessage = $unsupportedMessage;
        $this->invalidValueMessage = $invalidValueMessage;
        $this->findingMessage = $findingMessage;
        $this->moreFindingsMessage = $moreFindingsMessage;
    }
}
