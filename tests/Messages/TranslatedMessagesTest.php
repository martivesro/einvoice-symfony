<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Messages;

use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Validation\Finding;
use Martive\EInvoice\Validation\Messages\MessageException;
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

    /** The library's own German, without a catalogue of the application. */
    private const GERMAN_BUILT_IN = 'Der Rechnungsgesamtbetrag einschließlich Umsatzsteuer (BT-112) stimmt nicht: im Dokument 865.51, aber Gesamtbetrag ohne Umsatzsteuer (BT-109) 730.00 + Umsatzsteuer (BT-110) 135.50 = 865.50.';

    private const DANISH = 'Fakturabeløbet med moms (BT-112) er 865.51, men beløb uden moms (BT-109) 730.00 + moms (BT-110) 135.50 = 865.50.';

    private const SLOVAK_APP = ['default_locale' => 'sk', 'translator' => ['enabled' => true]];

    private const GERMAN_APP = ['default_locale' => 'de', 'translator' => ['enabled' => true]];

    public function testTheTranslatorKnowsTheBuiltInCatalogues(): void
    {
        $messages = $this->features()->messages;
        $finding = self::wrongTotal();

        self::assertSame(self::SLOVAK, $messages->translate($finding, 'sk'));
        self::assertSame(self::SLOVAK, $messages->translate($finding, 'sk_SK'));
        self::assertSame(self::ENGLISH, $messages->translate($finding, 'fr'));
    }

    public function testGermanAndDanishNeedNoCatalogueOfYourOwn(): void
    {
        $messages = $this->features()->messages;
        $finding = self::wrongTotal();

        self::assertSame(self::GERMAN_BUILT_IN, $messages->translate($finding, 'de'));
        self::assertSame(self::GERMAN_BUILT_IN, $messages->translate($finding, 'de_AT'));
        self::assertSame(self::DANISH, $messages->translate($finding, 'da'));
    }

    public function testCatalogueDirectoriesAreAddedOnTop(): void
    {
        $messages = $this->features(['messages' => ['catalogue_dirs' => [__DIR__ . '/../Fixtures/messages']]])->messages;
        $finding = self::wrongTotal();

        self::assertSame(self::GERMAN, $messages->translate($finding, 'de'));
        self::assertSame(self::SLOVAK, $messages->translate($finding, 'sk'));
    }

    public function testOnlyPlainArrayCatalogueFilesAreRead(): void
    {
        $dir = self::temporaryDirectory();
        // Not named after a locale: never read, so its code never runs.
        \file_put_contents($dir . '/helpers.php', "<?php \\touch(__DIR__ . '/helpers-ran');");
        \file_put_contents($dir . '/de.php', "<?php\n\ndeclare(strict_types=1);\n\n// German.\nreturn ['BR-CO-15' => 'Eigene ' . 'Meldung.'];\n");
        try {
            $message = $this->features(['messages' => ['catalogue_dirs' => [$dir]]])->messages->translate(self::wrongTotal(), 'de');
            self::assertFileDoesNotExist($dir . '/helpers-ran');
        } finally {
            self::removeDirectory($dir);
        }

        self::assertSame('Eigene Meldung.', $message);
    }

    public function testACatalogueFileWithCodeIsRefusedAndNeverRun(): void
    {
        $dir = self::temporaryDirectory();
        \file_put_contents($dir . '/de.php', "<?php \\touch(__DIR__ . '/de-ran'); return ['BR-CO-15' => 'Meldung'];");
        $refused = false;
        try {
            // The catalogues are read when the MessageTranslator service is created.
            $this->features(['messages' => ['catalogue_dirs' => [$dir]]]);
        } catch (MessageException) {
            $refused = true;
        } finally {
            $ran = \is_file($dir . '/de-ran');
            self::removeDirectory($dir);
        }

        self::assertTrue($refused, 'A catalogue file with code is refused.');
        self::assertFalse($ran, 'A catalogue file with code is never run.');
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

    public function testTheConstraintSpeaksGermanWithoutACatalogueOfYourOwn(): void
    {
        $violations = $this->validator([], self::GERMAN_APP)->validate(self::fixture('invoice-wrong-total.xml'), new EInvoice(
            validate: true,
            findingMessage: '{{ rule }}|{{ message }}',
        ));

        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = (string) $violation->getMessage();
        }
        self::assertContains('BR-CO-15|' . self::GERMAN_BUILT_IN, $messages);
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

    public function testTheCommandPrintsDanishWithoutACatalogueOfYourOwn(): void
    {
        $tester = $this->tester();

        $tester->execute(['file' => self::path('invoice-wrong-total.xml'), '--validate' => true, '--locale' => 'da']);

        self::assertStringContainsString('[BR-CO-15] ' . self::DANISH, self::unwrapped($tester));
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

    public function testALocaleWithScriptAndRegionUsesItsLanguage(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['file' => self::path('invoice-wrong-total.xml'), '--validate' => true, '--locale' => 'de_Latn_DE']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('[BR-CO-15] ' . self::GERMAN_BUILT_IN, self::unwrapped($tester));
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

    private static function temporaryDirectory(): string
    {
        $dir = \sys_get_temp_dir() . '/einvoice-catalogues-' . \bin2hex(\random_bytes(4));
        \mkdir($dir);

        return $dir;
    }

    private static function removeDirectory(string $dir): void
    {
        $files = \glob($dir . '/*');
        foreach ($files === false ? [] : $files as $file) {
            \unlink($file);
        }
        \rmdir($dir);
    }

    /** SymfonyStyle wraps long messages to the terminal width. */
    private static function unwrapped(CommandTester $tester): string
    {
        return (string) \preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
