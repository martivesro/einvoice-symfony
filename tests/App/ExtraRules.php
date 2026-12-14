<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Model\Invoice;
use Martive\EInvoice\Validation\Finding;
use Martive\EInvoice\Validation\RuleSet;

/** An application rule set, for every invoice. */
final readonly class ExtraRules implements RuleSet
{
    public function id(): string
    {
        return 'app-extra';
    }

    public function validate(Invoice $invoice): iterable
    {
        if ($invoice->buyerReference === null) {
            yield Finding::warning('APP-001', 'Our customers always send a buyer reference (BT-10).', 'BT-10');
        }
        yield Finding::warning('APP-002', 'Checked by the application rule set.');
    }
}
