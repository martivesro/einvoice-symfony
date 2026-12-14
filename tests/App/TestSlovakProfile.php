<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Country\CountryProfile;
use Martive\EInvoice\Validation\RuleSet;

/** Replaces the library's Slovak profile. */
final readonly class TestSlovakProfile implements CountryProfile
{
    public function countryCode(): string
    {
        return 'sk';
    }

    public function rules(): RuleSet
    {
        return new TestSlovakRules();
    }
}
