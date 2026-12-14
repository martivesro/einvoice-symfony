<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Country\Sk\Sapi\SapiClient;

/** Asks for the default client by type and for the "acme" client by argument name. */
final readonly class SapiClientsHolder
{
    public function __construct(
        public SapiClient $sapiClient,
        public SapiClient $acmeSapiClient,
    ) {}
}
