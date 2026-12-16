<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Validation;

use Martive\EInvoice\Country\CountryProfiles;
use Martive\EInvoice\Validation\Finding;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoiceBundle\MartiveEInvoiceBundle;
use Martive\EInvoiceBundle\Tests\App\ExtraRules;
use Martive\EInvoiceBundle\Tests\App\ServicesHolder;
use Martive\EInvoiceBundle\Tests\App\TestCzechProfile;
use Martive\EInvoiceBundle\Tests\App\TestSlovakProfile;
use Martive\EInvoiceBundle\Tests\App\TestSlovakRules;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class ValidatorServiceTest extends BundleTestCase
{
    public function testTheDefaultValidatorRunsTheLibraryDefault(): void
    {
        $services = $this->services();
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        $report = $services->validator->validate($invoice);

        self::assertTrue($report->isValid());
        self::assertSame(
            \array_map(static fn($set): string => $set->id(), Validator::default()->ruleSets()),
            \array_map(static fn($set): string => $set->id(), $services->validator->ruleSets()),
        );
        self::assertSame(CountryProfiles::builtIn()->countryCodes(), $services->countryProfiles->countryCodes());
        self::assertSame(['SK', 'BE', 'DK', 'DE'], $services->countryProfiles->countryCodes());
    }

    /**
     * Core 0.2 routes a document that claims XRechnung (BT-24) to the
     * XRechnung rules instead of the Peppol rules, whatever the seller's
     * country, when PeppolRules gets the country profiles. The bundle's
     * validator, built from its own CountryProfiles service, must do the same.
     */
    public function testAnXRechnungDocumentIsValidatedLikeTheLibraryDefault(): void
    {
        $services = $this->services();
        $invoice = $services->reader->read(self::fixture('de-xrechnung.xml'))->invoice;
        self::assertStringContainsString('xrechnung', (string) $invoice->customizationId);

        $bundle = $services->validator->validate($invoice);
        $library = Validator::default()->validate($invoice);

        $describe = static fn(Finding $f): string => $f->severity->value . ' ' . $f;
        self::assertSame(\array_map($describe, $library->findings), \array_map($describe, $bundle->findings));
        self::assertTrue($bundle->isValid(), \implode("\n", \array_map($describe, $bundle->findings)));
    }

    public function testXRechnungRulesReplaceThePeppolRulesForADocumentThatClaimsXRechnung(): void
    {
        $services = $this->services();
        // Without a buyer reference (BT-10), XRechnung reports BR-DE-15; the
        // Peppol BIS rules on their own would report PEPPOL-EN16931-R004 instead.
        $invoice = $services->reader->read(\preg_replace('#<cbc:BuyerReference>[^<]*</cbc:BuyerReference>#', '', self::fixture('de-xrechnung.xml')) ?? '')->invoice;
        self::assertNull($invoice->buyerReference);

        $report = $services->validator->validate($invoice);

        self::assertTrue($report->hasRule('BR-DE-15'), \implode(', ', $report->ruleIds()));
        self::assertFalse($report->hasRule('PEPPOL-EN16931-R004'));
        self::assertSame(
            \array_map(static fn(Finding $f): string => (string) $f, Validator::default()->validate($invoice)->findings),
            \array_map(static fn(Finding $f): string => (string) $f, $report->findings),
        );
    }

    public function testFatalFindingsMakeTheReportInvalid(): void
    {
        $services = $this->services();
        $invoice = $services->reader->read(self::fixture('invoice-wrong-total.xml'))->invoice;

        $report = $services->validator->validate($invoice);

        self::assertFalse($report->isValid());
        self::assertTrue($report->hasRule('BR-CO-15'));
    }

    public function testSanityRulesAreOffByDefaultAndAddedWhenEnabled(): void
    {
        $without = $this->services();
        $invoice = $without->reader->read(self::fixture('invoice.xml'))->invoice;
        self::assertFalse($without->validator->validate($invoice)->hasRule('MRT-003'));
        $this->tearDown();

        $with = $this->services(['validation' => ['sanity_rules' => true]]);

        $report = $with->validator->validate($invoice);
        // The fixture's IBAN has wrong check digits on purpose.
        self::assertTrue($report->hasRule('MRT-003'));
        self::assertTrue($report->isValid(), 'Sanity rules only warn.');
    }

    public function testSanityMaxDaysAheadIsPassedOn(): void
    {
        $services = $this->services(['validation' => ['sanity_rules' => true, 'sanity_max_days_ahead' => 100_000]]);
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        self::assertFalse($services->validator->validate($invoice)->hasRule('MRT-001'));
    }

    public function testTheEn16931PresetLeavesOutPeppolAndCountryRules(): void
    {
        $services = $this->services(['validation' => ['preset' => 'en16931']]);

        self::assertSame(
            \array_map(static fn($set): string => $set->id(), Validator::en16931()->ruleSets()),
            \array_map(static fn($set): string => $set->id(), $services->validator->ruleSets()),
        );
    }

    public function testAnUnknownPresetIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->services(['validation' => ['preset' => 'schematron']]);
    }

    public function testAutoconfiguredRuleSetsAndProfilesArePickedUp(): void
    {
        $services = $this->services(configure: static function (ContainerBuilder $container): void {
            $container->register(ExtraRules::class)->setAutoconfigured(true);
            $container->register(TestCzechProfile::class)->setAutoconfigured(true);
        });
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        $report = $services->validator->validate($invoice);

        self::assertCount(1, $report->forRule('APP-002'));
        self::assertSame([...CountryProfiles::builtIn()->countryCodes(), 'CZ'], $services->countryProfiles->countryCodes());
        self::assertFalse($report->hasRule('APP-CZ-001'), 'Czech rules run for Czech sellers only.');
    }

    public function testExplicitlyTaggedServicesArePickedUp(): void
    {
        $services = $this->services(configure: static function (ContainerBuilder $container): void {
            $container->register(ExtraRules::class)->addTag(MartiveEInvoiceBundle::RULE_SET_TAG);
            $container->register(TestCzechProfile::class)->addTag(MartiveEInvoiceBundle::COUNTRY_PROFILE_TAG);
        });
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        self::assertTrue($services->validator->validate($invoice)->hasRule('APP-002'));
        self::assertNotNull($services->countryProfiles->for('cz'));
    }

    public function testATaggedProfileReplacesTheBuiltInOneForItsCountry(): void
    {
        $services = $this->services(configure: static function (ContainerBuilder $container): void {
            $container->register(TestSlovakProfile::class)->setAutoconfigured(true);
            // Its rule set is a service too, as it would be when it sits in
            // src/: it must still run for Slovak sellers only, and only once.
            $container->register(TestSlovakRules::class)->setAutoconfigured(true);
        });
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        $report = $services->validator->validate($invoice);

        self::assertInstanceOf(TestSlovakProfile::class, $services->countryProfiles->for('SK'));
        self::assertCount(1, $report->forRule('APP-SK-001'));
        self::assertNotContains(TestSlovakRules::class, \array_map(static fn($set): string => $set::class, $services->validator->ruleSets()));
    }

    public function testACountryRuleSetIsNeverAppendedOnItsOwn(): void
    {
        // Not even with the en16931 preset, which runs no country rules:
        // appended, it would run for every invoice.
        $services = $this->services(['validation' => ['preset' => 'en16931']], static function (ContainerBuilder $container): void {
            $container->register(TestSlovakRules::class)->setAutoconfigured(true);
            $container->register(ExtraRules::class)->setAutoconfigured(true);
        });
        $invoice = $services->reader->read(self::fixture('invoice.xml'))->invoice;

        $report = $services->validator->validate($invoice);

        self::assertFalse($report->hasRule('APP-SK-001'));
        self::assertTrue($report->hasRule('APP-002'));
    }

    /**
     * @param array<string, mixed>                 $config
     * @param (\Closure(ContainerBuilder): void)|null $configure
     */
    private function services(array $config = [], ?\Closure $configure = null): ServicesHolder
    {
        $holder = $this->bootKernel($config, configure: static function (ContainerBuilder $container) use ($configure): void {
            $container->register(ServicesHolder::class)->setAutowired(true)->setPublic(true);
            if ($configure !== null) {
                $configure($container);
            }
        })->getContainer()->get(ServicesHolder::class);
        self::assertInstanceOf(ServicesHolder::class, $holder);

        return $holder;
    }

    private static function fixture(string $name): string
    {
        return (string) \file_get_contents(__DIR__ . '/../Fixtures/' . $name);
    }
}
