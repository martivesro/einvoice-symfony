<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Country\CountryProfile;
use Martive\EInvoice\Validation\RuleSet;

/** A profile for a country the library has none for. */
final readonly class TestCzechProfile implements CountryProfile
{
    public function countryCode(): string
    {
        return 'CZ';
    }

    public function rules(): RuleSet
    {
        return new TestCzechRules();
    }
}
