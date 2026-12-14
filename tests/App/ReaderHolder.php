<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Reader\InvoiceReader;

/** A stand-in for an application service that type-hints the reader. */
final readonly class ReaderHolder
{
    public function __construct(
        public InvoiceReader $reader,
    ) {}
}
