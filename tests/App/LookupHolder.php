<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Peppol\Lookup\ParticipantLookup;

/** Asks for the Peppol lookup by type, as an application would. */
final readonly class LookupHolder
{
    public function __construct(
        public ParticipantLookup $lookup,
    ) {}
}
