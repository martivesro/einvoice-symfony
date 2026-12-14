<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoiceBundle\Validator\Constraints\EInvoice;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** A form model, the way an application would use the constraint. */
final class InvoiceUpload
{
    public function __construct(
        #[EInvoice]
        public ?UploadedFile $file = null,
        #[EInvoice(validate: true, maxFindings: 1, findingMessage: 'Rule {{ rule }} broken.')]
        public ?string $xml = null,
    ) {}
}
