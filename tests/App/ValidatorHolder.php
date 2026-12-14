<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class ValidatorHolder
{
    public function __construct(
        public ValidatorInterface $validator,
    ) {}
}
