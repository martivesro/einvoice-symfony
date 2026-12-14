<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\Validator;

use Martive\EInvoice\Exception\MalformedXmlException;
use Martive\EInvoiceBundle\Tests\App\InvoiceUpload;
use Martive\EInvoiceBundle\Tests\App\ValidatorHolder;
use Martive\EInvoiceBundle\Tests\BundleTestCase;
use Martive\EInvoiceBundle\Validator\Constraints\EInvoice;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class EInvoiceConstraintTest extends BundleTestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @\unlink($file);
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    public function testAReadableInvoiceStringPasses(): void
    {
        $violations = $this->validator()->validate(self::fixture('invoice.xml'), new EInvoice());

        self::assertCount(0, $violations);
    }

    public function testWithoutValidateAnInvalidButReadableInvoicePasses(): void
    {
        $violations = $this->validator()->validate(self::fixture('invoice-wrong-total.xml'), new EInvoice());

        self::assertCount(0, $violations);
    }

    public function testNullAndTheEmptyStringPass(): void
    {
        $validator = $this->validator();

        self::assertCount(0, $validator->validate(null, new EInvoice(validate: true)));
        self::assertCount(0, $validator->validate('', new EInvoice(validate: true)));
    }

    public static function unreadable(): \Generator
    {
        yield 'not XML' => ['just text', EInvoice::MALFORMED_ERROR, 'The file is not well-formed XML, and not a PDF or ISDOCX holding an e-invoice.'];
        yield 'a DOCTYPE' => ['<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><x>&a;</x>', EInvoice::UNSAFE_ERROR, 'The file was refused: it is too large or could be an attack.'];
        yield 'XML, not an invoice' => ['<Order xmlns="urn:oasis:names:specification:ubl:schema:xsd:Order-2"/>', EInvoice::UNSUPPORTED_ERROR, 'The file is not an e-invoice in a supported format.'];
        yield 'an unreadable amount' => [
            \str_replace('<cbc:PayableAmount currencyID="EUR">765.50', '<cbc:PayableAmount currencyID="EUR">seven', self::fixture('invoice.xml')),
            EInvoice::INVALID_VALUE_ERROR,
            'The e-invoice holds an amount or a date that cannot be read.',
        ];
    }

    #[DataProvider('unreadable')]
    public function testAnUnreadableStringGivesOneViolationWithTheCodeOfItsCause(string $bytes, string $code, string $message): void
    {
        $violations = $this->validator()->validate($bytes, new EInvoice(validate: true));

        self::assertSame([[$code, $message]], self::violations($violations));
    }

    public function testWithValidateEachFatalFindingIsAViolation(): void
    {
        $violations = $this->validator()->validate(self::fixture('invoice-wrong-total.xml'), new EInvoice(validate: true));

        self::assertCount(2, $violations);
        // The order of findings is the core's business, not this bundle's.
        $messages = [(string) $violations->get(0)->getMessage(), (string) $violations->get(1)->getMessage()];
        \sort($messages);
        self::assertSame(EInvoice::FATAL_FINDING_ERROR, $violations->get(0)->getCode());
        self::assertSame(EInvoice::FATAL_FINDING_ERROR, $violations->get(1)->getCode());
        self::assertStringStartsWith('The e-invoice breaks rule BR-CO-15: The invoice total with VAT (BT-112) is 865.51', $messages[0]);
        self::assertStringStartsWith('The e-invoice breaks rule BR-CO-16: ', $messages[1]);
    }

    public function testWithValidateWarningsDoNotCount(): void
    {
        $violations = $this->validator(['validation' => ['sanity_rules' => true]])
            ->validate(self::fixture('invoice.xml'), new EInvoice(validate: true));

        self::assertCount(0, $violations);
    }

    public function testMaxFindingsCapsTheViolationsAndCountsTheRest(): void
    {
        // The ISDOC fixture is readable but far from EN 16931: many fatal findings.
        $violations = $this->validator()->validate(self::fixture('invoice.isdoc'), new EInvoice(validate: true, maxFindings: 3));

        self::assertCount(4, $violations);
        self::assertSame(EInvoice::MORE_FINDINGS_ERROR, $violations->get(3)->getCode());
        self::assertMatchesRegularExpression('/^The e-invoice breaks \d+ more rules\.$/', (string) $violations->get(3)->getMessage());
    }

    public function testAnUploadedFileIsReadWithoutItsPathEverAppearing(): void
    {
        $validator = $this->validator();

        $good = $this->upload(self::fixture('invoice.xml'));
        self::assertCount(0, $validator->validate($good, new EInvoice(validate: true)));

        $broken = $this->upload(self::fixture('invoice-wrong-total.xml'));
        self::assertCount(0, $validator->validate($broken, new EInvoice()));
        $violations = $validator->validate($broken, new EInvoice(validate: true));
        self::assertCount(2, $violations);

        $notXml = $this->upload('%PDF-1.7 but no invoice inside');
        $violations = $validator->validate($notXml, new EInvoice());
        self::assertCount(1, $violations);
        foreach ([$broken, $notXml] as $file) {
            foreach ($validator->validate($file, new EInvoice(validate: true)) as $violation) {
                self::assertStringNotContainsString($file->getPathname(), (string) $violation->getMessage());
                self::assertStringNotContainsString(\basename($file->getPathname()), (string) $violation->getMessage());
            }
        }
    }

    public function testAMissingFileIsUnreadable(): void
    {
        $violations = $this->validator()->validate(new \SplFileInfo(__DIR__ . '/does-not-exist.xml'), new EInvoice());

        self::assertSame([[EInvoice::UNREADABLE_FILE_ERROR, 'The file could not be read.']], self::violations($violations));
    }

    public function testAFileOverTheLimitIsRefusedBeforeReading(): void
    {
        $file = $this->upload(\str_repeat(' ', 2048) . self::fixture('invoice.xml'));

        $violations = $this->validator(['max_bytes' => 1024, 'max_container_bytes' => 1024])->validate($file, new EInvoice());

        self::assertSame([[EInvoice::UNSAFE_ERROR, 'The file was refused: it is too large or could be an attack.']], self::violations($violations));
    }

    public function testTheCauseOfAReadErrorIsKeptForLogging(): void
    {
        $violations = $this->validator()->validate('not xml', new EInvoice());

        self::assertInstanceOf(MalformedXmlException::class, $violations->get(0)->getCause());
    }

    public function testWorksAsAnAttributeOnProperties(): void
    {
        $upload = new InvoiceUpload(
            $this->upload('<Order xmlns="urn:oasis:names:specification:ubl:schema:xsd:Order-2"/>'),
            self::fixture('invoice-wrong-total.xml'),
        );

        $violations = $this->validator()->validate($upload);

        self::assertCount(3, $violations);
        self::assertSame('file', $violations->get(0)->getPropertyPath());
        self::assertSame(EInvoice::UNSUPPORTED_ERROR, $violations->get(0)->getCode());
        self::assertSame('xml', $violations->get(1)->getPropertyPath());
        self::assertMatchesRegularExpression('/^Rule BR-CO-1[56] broken\\.$/', (string) $violations->get(1)->getMessage());
        self::assertSame(EInvoice::MORE_FINDINGS_ERROR, $violations->get(2)->getCode());
        self::assertSame('The e-invoice breaks 1 more rules.', $violations->get(2)->getMessage());
    }

    public function testOtherTypesAreAnInvalidTypeViolation(): void
    {
        // Symfony turns the validator's UnexpectedValueException into this violation.
        $violations = $this->validator()->validate(42, new EInvoice());

        self::assertCount(1, $violations);
        self::assertStringContainsString('should be of type string|\\SplFileInfo', (string) $violations->get(0)->getMessage());
    }

    public function testMaxFindingsMustBePositive(): void
    {
        $this->expectException(ConstraintDefinitionException::class);
        new EInvoice(maxFindings: 0);
    }

    public function testErrorNamesAreKnown(): void
    {
        self::assertSame('UNSAFE_ERROR', EInvoice::getErrorName(EInvoice::UNSAFE_ERROR));
        self::assertSame('FATAL_FINDING_ERROR', EInvoice::getErrorName(EInvoice::FATAL_FINDING_ERROR));
    }

    /** @param array<string, mixed> $config */
    private function validator(array $config = []): ValidatorInterface
    {
        $holder = $this->bootKernel($config, configure: static function (ContainerBuilder $container): void {
            $container->register(ValidatorHolder::class)->setAutowired(true)->setPublic(true);
        })->getContainer()->get(ValidatorHolder::class);
        self::assertInstanceOf(ValidatorHolder::class, $holder);

        return $holder->validator;
    }

    private function upload(string $bytes): UploadedFile
    {
        $path = \tempnam(\sys_get_temp_dir(), 'einvoice-upload');
        self::assertIsString($path);
        \file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, 'invoice.xml', 'application/xml', null, true);
    }

    /** @return list<array{string|null, string}> */
    private static function violations(ConstraintViolationListInterface $violations): array
    {
        $result = [];
        foreach ($violations as $violation) {
            $result[] = [$violation->getCode(), (string) $violation->getMessage()];
        }

        return $result;
    }

    private static function fixture(string $name): string
    {
        return (string) \file_get_contents(__DIR__ . '/../Fixtures/' . $name);
    }
}
