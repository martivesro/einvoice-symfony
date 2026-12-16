<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Country\CountryRuleSet;
use Martive\EInvoice\Model\Invoice;
use Martive\EInvoice\Validation\Finding;

/** Country rules of TestSlovakProfile: one finding, to see whether and how often they run. */
final readonly class TestSlovakRules implements CountryRuleSet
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
