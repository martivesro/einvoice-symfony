<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Validation;

use Martive\EInvoice\Country\CountryProfile;
use Martive\EInvoice\Country\CountryProfiles;
use Martive\EInvoice\Validation\RuleSet;
use Martive\EInvoice\Validation\Validator;

/**
 * Builds the CountryProfiles registry and the Validator from the bundle
 * configuration and the tagged services. Used by the container only.
 *
 * @internal
 */
final class ValidatorFactory
{
    public const PRESET_PEPPOL = 'peppol';
    public const PRESET_EN16931 = 'en16931';

    /**
     * The library's built-in profiles, then every tagged profile in tag
     * priority order. A profile for a country that already has one replaces
     * it, exactly as CountryProfiles::with() does.
     *
     * @param iterable<CountryProfile> $profiles
     */
    public static function countryProfiles(iterable $profiles): CountryProfiles
    {
        $registry = CountryProfiles::builtIn();
        foreach ($profiles as $profile) {
            $registry = $registry->with($profile);
        }

        return $registry;
    }

    /**
     * @param iterable<RuleSet> $extraRuleSets tagged rule sets, appended after the preset and the sanity rules
     */
    public static function validator(
        string $preset,
        CountryProfiles $profiles,
        ?RuleSet $sanityRules,
        iterable $extraRuleSets,
    ): Validator {
        $validator = match ($preset) {
            self::PRESET_PEPPOL => Validator::default($profiles),
            self::PRESET_EN16931 => Validator::en16931(),
            default => throw new \InvalidArgumentException(\sprintf('Unknown validation preset "%s".', $preset)),
        };
        if ($sanityRules !== null) {
            $validator = $validator->with($sanityRules);
        }

        // A country's rule set is often a service of its own too (it sits in
        // src/ and implements RuleSet, so autoconfiguration tags it). Its
        // profile already runs it for invoices from that country; appending
        // it as well would run it for every invoice. Skip those, unless the
        // preset runs no country rules at all.
        $countryRuleClasses = [];
        foreach ($preset === self::PRESET_PEPPOL ? $profiles->countryCodes() : [] as $code) {
            $profile = $profiles->for($code);
            if ($profile !== null) {
                $countryRuleClasses[$profile->rules()::class] = true;
            }
        }
        $extra = [];
        foreach ($extraRuleSets as $ruleSet) {
            if (!isset($countryRuleClasses[$ruleSet::class])) {
                $extra[] = $ruleSet;
            }
        }

        return $validator->with(...$extra);
    }
}
