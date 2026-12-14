<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoiceBundle\Sapi\SapiClientFactory;

/** An application service that builds SAPI clients at runtime. */
final readonly class FactoryHolder
{
    public function __construct(
        public SapiClientFactory $factory,
    ) {}
}
