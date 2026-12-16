<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Twig\Environment;

final readonly class TwigHolder
{
    public function __construct(
        public Environment $twig,
    ) {}
}
