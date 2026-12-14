<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Model\Invoice;
use Martive\EInvoice\Validation\Finding;
use Martive\EInvoice\Validation\RuleSet;

/** Country rules of TestSlovakProfile: one finding, to see whether and how often they run. */
final readonly class TestSlovakRules implements RuleSet
{
    public function id(): string
    {
        return 'app-sk';
    }

    public function validate(Invoice $invoice): iterable
    {
        yield Finding::fatal('APP-SK-001', 'Raised by the application\'s Slovak profile.');
    }
}
