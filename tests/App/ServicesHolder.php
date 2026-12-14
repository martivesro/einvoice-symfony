<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Country\CountryProfiles;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoice\Writer\InvoiceWriter;

/** A stand-in for an application service that type-hints every service the bundle always registers. */
final readonly class ServicesHolder
{
    public function __construct(
        public InvoiceReader $reader,
        public Validator $validator,
        public CountryProfiles $countryProfiles,
        public InvoiceWriter $writer,
    ) {}
}
