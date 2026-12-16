<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Messages;

use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Validation\Finding;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoiceBundle\Tests\App\FeaturesHolder;
use Martive\EInvoiceBundle\Tests\App\ValidatorHolder;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Martive\EInvoiceBundle\Validator\Constraints\EInvoice;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Finding messages in the current locale: the MessageTranslator service, the
 * EInvoice constraint and the einvoice:inspect command.
 */
final class TranslatedMessagesTest extends BundleTestCase
{
    private const ENGLISH = 'The invoice total with VAT (BT-112) is 865.51, but total without VAT (BT-109) 730.00 + VAT (BT-110) 135.50 = 865.50.';

    private const SLOVAK = 'Celková suma faktúry s DPH (BT-112) nesedí: v doklade 865.51, ale suma bez DPH (BT-109) 730.00 + DPH (BT-110) 135.50 = 865.50.';

    private const GERMAN = 'Der Gesamtbetrag mit Umsatzsteuer (BT-112) ist 865.51, erwartet 865.50.';

    private const SLOVAK_APP = ['default_locale' => 'sk', 'translator' => ['enabled' => true]];

    public function testTheTranslatorKnowsTheBuiltInCatalogues(): void
    {
        $messages = $this->features()->messages;
        $finding = self::wrongTotal();

        self::assertSame(self::SLOVAK, $messages->translate($finding, 'sk'));
        self::assertSame(self::SLOVAK, $messages->translate($finding, 'sk_SK'));
        self::assertSame(self::ENGLISH, $messages->translate($finding, 'fr'));
    }

    public function testCatalogueDirectoriesAreAddedOnTop(): void
    {
        $messages = $this->features(['messages' => ['catalogue_dirs' => [__DIR__ . '/../Fixtures/messages']]])->messages;
        $finding = self::wrongTotal();

        self::assertSame(self::GERMAN, $messages->translate($finding, 'de'));
        self::assertSame(self::SLOVAK, $messages->translate($finding, 'sk'));
    }

    public function testACatalogueDirectoryIsNotReadWhenTheContainerIsBuilt(): void
    {
        $kernel = $this->bootKernel(['messages' => ['catalogue_dirs' => [__DIR__ . '/does-not-exist']]]);

        self::assertTrue($kernel->getContainer()->has('kernel'));
    }

    public function testTheConstraintSpeaksTheApplicationLocale(): void
    {
        $violations = $this->validator([], self::SLOVAK_APP)->validate(self::fixture('invoice-wrong-total.xml'), new EInvoice(
            validate: true,
            findingMessage: '{{ rule }}|{{ message_key }}|{{ message }}',
        ));

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }
        self::assertContains('BR-CO-15|BR-CO-15|' . self::SLOVAK, $messages);
    }

    public function testTheConstraintStaysEnglishInAnEnglishApplication(): void
    {
        $violations = $this->validator()->validate(self::fixture('invoice-wrong-total.xml'), new EInvoice(
            validate: true,
            findingMessage: '{{ message }}',
        ));

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }
        self::assertContains(self::ENGLISH, $messages);
    }

    public function testTheCommandPrintsFindingsInTheApplicationLocale(): void
    {
        $tester = $this->tester([], self::SLOVAK_APP);

        $status = $tester->execute(['file' => self::path('invoice-wrong-total.xml'), '--validate' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('[BR-CO-15] ' . self::SLOVAK, self::unwrapped($tester));
    }

    public function testTheLocaleOptionWins(): void
    {
        $tester = $this->tester([], self::SLOVAK_APP);

        $tester->execute(['file' => self::path('invoice-wrong-total.xml'), '--validate' => true, '--locale' => 'en']);

        self::assertStringContainsString('[BR-CO-15] ' . self::ENGLISH, self::unwrapped($tester));
    }

    public function testJsonHasTheTranslatedMessageAndItsKey(): void
    {
        $tester = $this->tester(['messages' => ['catalogue_dirs' => [__DIR__ . '/../Fixtures/messages']]]);

        $tester->execute(['file' => self::path('invoice-wrong-total.xml'), '--validate' => true, '--format' => 'json', '--locale' => 'de']);

        $json = \json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        $validation = $json['validation'] ?? null;
        self::assertIsArray($validation);
        $findings = $validation['findings'] ?? null;
        self::assertIsArray($findings);
        self::assertContains([
            'rule_id' => 'BR-CO-15',
            'severity' => 'fatal',
            'message' => self::GERMAN,
            'term' => 'BT-112',
            'location' => null,
            'message_key' => 'BR-CO-15',
        ], $findings);
    }

    public function testALocaleWithoutTranslationsGivesEnglish(): void
    {
        $tester = $this->tester();

        $tester->execute(['file' => self::path('invoice-wrong-total.xml'), '--validate' => true, '--locale' => 'fr']);

        self::assertStringContainsString('[BR-CO-15] ' . self::ENGLISH, self::unwrapped($tester));
    }

    public function testRejectsALocaleThatIsNotALanguageCode(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['file' => self::path('invoice.xml'), '--locale' => '../../etc']);

        self::assertSame(Command::INVALID, $status);
        self::assertStringContainsString('The locale must be a language code', self::unwrapped($tester));
    }

    private static function wrongTotal(): Finding
    {
        $invoice = (new InvoiceReader())->read(self::fixture('invoice-wrong-total.xml'))->invoice;
        $findings = Validator::default()->validate($invoice)->forRule('BR-CO-15');
        self::assertCount(1, $findings);

        return $findings[0];
    }

    /** @param array<string, mixed> $config */
    private function features(array $config = []): FeaturesHolder
    {
        $holder = $this->bootKernel($config, configure: static function (ContainerBuilder $container): void {
            $container->register(FeaturesHolder::class)->setAutowired(true)->setPublic(true);
        })->getContainer()->get(FeaturesHolder::class);
        self::assertInstanceOf(FeaturesHolder::class, $holder);

        return $holder;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $framework
     */
    private function validator(array $config = [], array $framework = []): ValidatorInterface
    {
        $holder = $this->bootKernel($config, $framework, static function (ContainerBuilder $container): void {
            $container->register(ValidatorHolder::class)->setAutowired(true)->setPublic(true);
        })->getContainer()->get(ValidatorHolder::class);
        self::assertInstanceOf(ValidatorHolder::class, $holder);

        return $holder->validator;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $framework
     */
    private function tester(array $config = [], array $framework = []): CommandTester
    {
        $application = new Application($this->bootKernel($config, $framework));

        return new CommandTester($application->find('einvoice:inspect'));
    }

    private static function path(string $name): string
    {
        return __DIR__ . '/../Fixtures/' . $name;
    }

    private static function fixture(string $name): string
    {
        return (string) \file_get_contents(self::path($name));
    }

    /** SymfonyStyle wraps long messages to the terminal width. */
    private static function unwrapped(CommandTester $tester): string
    {
        return (string) \preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
