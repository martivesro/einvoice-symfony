<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Country\CountryRuleSet;
use Martive\EInvoice\Model\Invoice;
use Martive\EInvoice\Validation\Finding;

/** Country rules of TestCzechProfile: one finding, to see whether and how often they run. */
final readonly class TestCzechRules implements CountryRuleSet
{
    public function id(): string
    {
        return 'app-cz';
    }

    public function validate(Invoice $invoice): iterable
    {
        yield Finding::fatal('APP-CZ-001', 'Raised by the application\'s Czech profile.');
    }
}
