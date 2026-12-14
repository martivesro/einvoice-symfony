<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Country\Sk\Sapi\SapiClient;

final readonly class DefaultSapiClientHolder
{
    public function __construct(
        public SapiClient $client,
    ) {}
}
