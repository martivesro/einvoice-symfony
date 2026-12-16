# einvoice-symfony

[![CI](https://github.com/martivesro/einvoice-symfony/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/martivesro/einvoice-symfony/actions/workflows/ci.yml)
[![Latest version](https://img.shields.io/packagist/v/martive/einvoice-symfony)](https://packagist.org/packages/martive/einvoice-symfony)
[![PHP version](https://img.shields.io/packagist/dependency-v/martive/einvoice-symfony/php)](https://packagist.org/packages/martive/einvoice-symfony)
[![Downloads](https://img.shields.io/packagist/dt/martive/einvoice-symfony)](https://packagist.org/packages/martive/einvoice-symfony)

Symfony bundle for [martive/einvoice](https://github.com/martivesro/einvoice): read, validate and write European e-invoices (EN 16931 / Peppol BIS Billing 3.0) as autowirable services, check uploads with a validation constraint, inspect files from the console, and exchange documents with Slovak Peppol providers through SAPI-SK.

> **Status: early.** The core library is pre-1.0 and its API can still change; this bundle follows it. Everything below is tested, with the limits stated in each section: validation is the library's own implementation of the published rules (not the official Schematron), and the SAPI-SK client has **never been run against a real provider**.

## Install

```bash
composer require martive/einvoice-symfony
```

It installs the core library, [martive/einvoice](https://packagist.org/packages/martive/einvoice) `^0.1`, with it.

With Symfony Flex the bundle is enabled automatically. Without it, add it to `config/bundles.php`:

```php
return [
    // ...
    Martive\EInvoiceBundle\MartiveEInvoiceBundle::class => ['all' => true],
];
```

Optional packages, for the features that need them:

| Feature | Packages |
|---|---|
| SAPI-SK client and `SapiClientFactory` | a PSR-18 client and PSR-17 factories, e.g. `composer require symfony/http-client nyholm/psr7` |
| A PSR-20 clock for token expiry (the system clock otherwise) | `symfony/clock` |
| `CacheTokenStore` (tokens shared between processes) | `symfony/cache` (FrameworkBundle already requires it) |
| The `EInvoice` validation constraint | `symfony/validator` |

## Services

Every service is private; type-hint the class and autowiring does the rest.

| Class | What it is |
|---|---|
| `Martive\EInvoice\Reader\InvoiceReader` | Reads UBL, CII, ISDOC 6.x, ISDOCX, and PDFs with an embedded invoice (Factur-X, ZUGFeRD 2, XRechnung, ISDOC.PDF). Limits from `max_bytes` and `max_container_bytes` |
| `Martive\EInvoice\Validation\Validator` | `Validator::default()` (or `en16931()`), plus the sanity rules if enabled, your tagged rule sets and your tagged country profiles |
| `Martive\EInvoice\Country\CountryProfiles` | The registry the validator uses: the library's profiles plus yours |
| `Martive\EInvoice\Writer\InvoiceWriter` | Writes UBL 2.1 Invoice / CreditNote |
| `Martive\EInvoiceBundle\Sapi\SapiClientFactory` | Builds SAPI-SK clients at runtime (multi-tenant) |
| `Martive\EInvoice\Country\Sk\Sapi\SapiClient` | Only when a default client is configured; named clients autowire by argument name |

`InvoiceBuilder` and `FormatSniffer` are static entry points of the core library and need no service: use them directly.

### Read

```php
use Martive\EInvoice\Exception\EInvoiceException;
use Martive\EInvoice\Reader\InvoiceReader;

final class ReceivedInvoiceImporter
{
    public function __construct(
        private readonly InvoiceReader $reader,
    ) {}

    public function import(string $bytes): void
    {
        try {
            $result = $this->reader->read($bytes);
        } catch (EInvoiceException $e) {
            // UnsafeXmlException, MalformedXmlException,
            // UnsupportedDocumentException or InvalidValueException.
            return;
        }

        $result->format;                  // Format::UblInvoice, Cii, Isdoc, ...
        $result->container;               // Container::Pdf or Isdocx when the XML came out of one, else null
        $result->invoice->number;         // "FV-2026/000123"
        $result->invoice->totals->payable; // Brick\Math\BigDecimal, never a float
    }
}
```

To decide cheaply whether an upload is worth reading, `Martive\EInvoice\Reader\FormatSniffer::sniff($firstBytes)` and `::container($firstBytes)` look at the first bytes only.

### Validate

```php
use Martive\EInvoice\Validation\Validator;

public function __construct(private readonly Validator $validator) {}

$report = $this->validator->validate($invoice);
$report->isValid();   // false when any finding is fatal
$report->fatals();    // list<Finding>: ruleId, severity, message, term, location
$report->warnings();
```

By default this is the library's `Validator::default()`: the EN 16931 rules, the Peppol BIS Billing 3.0 rules, and the rules of the seller's country (BT-40) when a profile exists for it. With `validation.preset: en16931` it is `Validator::en16931()`: EN 16931 only, no Peppol and no country rules. `validation.sanity_rules: true` adds the library's own plausibility checks (`MRT-…`, warnings only).

**Your own rules.** Any service implementing `Martive\EInvoice\Validation\RuleSet` is tagged `martive_einvoice.rule_set` by autoconfiguration and appended to the validator, for every invoice:

```php
use Martive\EInvoice\Model\Invoice;
use Martive\EInvoice\Validation\{Finding, RuleSet};

final readonly class OurRules implements RuleSet
{
    public function id(): string
    {
        return 'our-rules';
    }

    public function validate(Invoice $invoice): iterable
    {
        if ($invoice->buyerReference === null) {
            yield Finding::warning('OUR-001', 'Our customers always send a buyer reference (BT-10).', 'BT-10');
        }
    }
}
```

**Your own country.** Any service implementing `Martive\EInvoice\Country\CountryProfile` is tagged `martive_einvoice.country_profile` and registered in the `CountryProfiles` registry with `CountryProfiles::withAll()`, after the library's built-in profiles: its rules run for invoices whose seller is in that country, and a profile for a country that already has one (e.g. `SK`) replaces it. How to write a profile is in the [core README](https://github.com/martivesro/einvoice#how-to-add-a-country).

A profile's rule set implements `Martive\EInvoice\Country\CountryRuleSet` (a `RuleSet` that marks it as belonging to a profile) and usually sits in `src/` too, so autoconfiguration tags it as well. The bundle never appends a tagged rule set for which the core's `CountryRules::isCountryOnly()` is true, with either preset: its profile runs it for invoices from its country, appended it would run for every invoice. A rule set that implements plain `RuleSet` is appended for every invoice. Without autoconfiguration, tag services yourself; the tags accept a `priority`.

### Write

```php
use Martive\EInvoice\Writer\InvoiceWriter;

$xml = $this->writer->write($invoice); // UBL Invoice, or CreditNote for a credit note
```

Validate before writing: the writer writes the model as it is and throws `UnwritableInvoiceException` instead of dropping a term UBL has no place for. Build invoices with the core's `Martive\EInvoice\Builder\InvoiceBuilder` (see the [core README](https://github.com/martivesro/einvoice#build-an-invoice)). `writer.pretty_print: true` indents the output.

> Written documents are checked by the library's own validator and, in the core's test suite, against the OASIS UBL 2.1 XSD. They have not been run through the official Peppol Schematron or sent through a real provider yet.

## SAPI-SK (Slovak Peppol providers)

> **Status: built from the public specification only.** The core's client implements SAPI-SK 1.0.0 as published in the official OpenAPI document. It is tested only against a fake HTTP client, in the core and in this bundle. **It has not been run against any real provider.** Reports from real use are welcome.

SAPI-SK is the Slovak standard API between business software and a Peppol provider. The client speaks HTTP through PSR-18 and PSR-17, so install a client first, for example `composer require symfony/http-client nyholm/psr7`. Symfony then registers `Psr\Http\Client\ClientInterface`, and its `Psr18Client` also serves as the request and stream factory.

### Many companies, credentials in your database: `SapiClientFactory`

This is the main way to use SAPI-SK in an application that serves several customers, each with its own provider credentials. Configuration cannot hold those, so build a client when you need one:

```php
use App\Entity\Company;
use Martive\EInvoice\Country\Sk\Sapi\{ClientCredentials, ReceivedDocumentStatus, SapiOptions};
use Martive\EInvoiceBundle\Sapi\SapiClientFactory;

final class InboxPoller
{
    public function __construct(
        private readonly SapiClientFactory $sapi,
        private readonly SecretVault $vault, // wherever you keep the secrets
    ) {}

    public function poll(Company $company): void
    {
        $client = $this->sapi->create(
            $company->getSapiBaseUrl(),                    // e.g. "https://provider.example/sapi"
            new ClientCredentials($company->getSapiClientId(), $this->vault->sapiSecret($company)),
            $company->getDic(),                            // "2021234567", "0245:2021234567" or a ParticipantId
            new SapiOptions(extraHeaders: ['X-Tenant' => $company->getSapiTenant()]), // optional
        );

        foreach ($client->listReceived(ReceivedDocumentStatus::Received) as $summary) {
            $document = $client->fetchDocument($summary->documentId);
            // ... store $document->payload safely, then:
            $client->acknowledge($summary->documentId);
        }
    }
}
```

The bundle's `SapiClientFactory` is a container service around the core's `Martive\EInvoice\Country\Sk\Sapi\SapiClientFactory`, with the same `create()`, `createWithSecret()` and `tokenStore()`. It takes the HTTP client, the factories, the clock and the token store from the container (configured under `martive_einvoice.sapi`, see below). Every client it builds shares one token store, so clients for the same provider account reuse one access token. `ClientCredentials` hides the secret from `var_dump()` and exceptions never contain it.

**Reading does not acknowledge.** Listing and fetching leave a document untouched; only `acknowledge()` tells the provider it was handed over. Acknowledge after storing it. Sending, errors and the rest of the client are described in the [core README](https://github.com/martivesro/einvoice#fetch-received-invoices-sapi-sk).

### One company, credentials in configuration

```yaml
# config/packages/martive_einvoice.yaml
martive_einvoice:
    sapi:
        base_url: 'https://provider.example/sapi'
        client_id: '%env(SAPI_CLIENT_ID)%'
        client_secret: '%env(SAPI_CLIENT_SECRET)%'   # a Symfony secret or env var, never plain text
        participant_id: '0245:2021234567'
```

```php
use Martive\EInvoice\Country\Sk\Sapi\SapiClient;

public function __construct(private readonly SapiClient $sapi) {}
```

Keep the secret out of the repository with `bin/console secrets:set SAPI_CLIENT_SECRET` (or a real environment variable). An `%env()%` value is read at runtime and is not written into the compiled container.

Several fixed companies get named clients; each one is autowired by the argument name `$<name>SapiClient`:

```yaml
martive_einvoice:
    sapi:
        clients:
            acme:
                base_url: 'https://provider.example/sapi'
                client_id: '%env(ACME_SAPI_CLIENT_ID)%'
                client_secret: '%env(ACME_SAPI_CLIENT_SECRET)%'
                participant_id: '2029876541'
                extra_headers: { X-Tenant: acme }
```

```php
public function __construct(private readonly SapiClient $acmeSapiClient) {}
```

The client is built when first used, so a wrong `participant_id` throws the core's `InvalidArgumentException` then, not at compile time (the value may come from an env var).

### HTTP services and token store

By default the client uses `Psr\Http\Client\ClientInterface`; as request and stream factory `Psr\Http\Message\RequestFactoryInterface` / `StreamFactoryInterface` when registered, else the PSR-18 client when it implements them (Symfony's `Psr18Client` does); `Psr\Clock\ClockInterface` when registered (symfony/clock), else the system clock. Set `http_client`, `request_factory`, `stream_factory`, `clock` or `token_store` under `sapi` to other service ids; these apply to the factory and to every client, and a named client can override them.

If SAPI-SK is configured and no PSR-18 client or PSR-17 factory can be found, the container fails to compile with a message that names the packages to install. Using `SapiClientFactory` without an HTTP client fails the same way; an application that uses neither does not need an HTTP client at all.

**Sharing tokens between processes.** By default tokens live in memory, per PHP process, so every worker and every web request fetches its own; providers rate-limit the token endpoint. `Martive\EInvoiceBundle\Sapi\CacheTokenStore` keeps them in a PSR-6 cache pool instead:

```yaml
# config/packages/cache.yaml
framework:
    cache:
        pools:
            sapi_tokens.cache: { adapter: cache.adapter.redis }   # or any adapter your workers share

# config/services.yaml
services:
    Martive\EInvoiceBundle\Sapi\CacheTokenStore:
        arguments: ['@sapi_tokens.cache']

# config/packages/martive_einvoice.yaml
martive_einvoice:
    sapi:
        token_store: Martive\EInvoiceBundle\Sapi\CacheTokenStore
```

An access token is a credential. Use a pool that only your application reads, not one shared with other applications, and do not put it where others can read the files. Each entry expires with its token; the keys come from the token URL, client id and scope, never from the secret.

## Validation constraint

With `symfony/validator` installed, `Martive\EInvoiceBundle\Validator\Constraints\EInvoice` checks that a value is an e-invoice the library can read. It works on a `string` of bytes and on any `\SplFileInfo` (so `File` and `UploadedFile`), as an attribute or standalone:

```php
use Martive\EInvoiceBundle\Validator\Constraints\EInvoice;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;

final class InvoiceUpload
{
    #[Assert\NotNull]
    #[EInvoice(validate: true, maxFindings: 10)]
    public ?UploadedFile $file = null;
}

$violations = $validator->validate($bytes, new EInvoice());
```

| Option | Default | |
|---|---|---|
| `validate` | `false` | `false`: the value must be a readable e-invoice. `true`: also run the bundle's `Validator` service; every fatal finding is a violation (warnings never are) |
| `maxFindings` | `20` | At most this many finding violations, then one that counts the rest |
| `unreadableFileMessage` | `The file could not be read.` | Code `EInvoice::UNREADABLE_FILE_ERROR` |
| `unsafeMessage` | `The file was refused: it is too large or could be an attack.` | `UNSAFE_ERROR` (`UnsafeXmlException`, or a file over the reader's limits, refused before reading it) |
| `malformedMessage` | `The file is not well-formed XML, and not a PDF or ISDOCX holding an e-invoice.` | `MALFORMED_ERROR` (`MalformedXmlException`) |
| `unsupportedMessage` | `The file is not an e-invoice in a supported format.` | `UNSUPPORTED_ERROR` (`UnsupportedDocumentException`) |
| `invalidValueMessage` | `The e-invoice holds an amount or a date that cannot be read.` | `INVALID_VALUE_ERROR` (`InvalidValueException`) |
| `findingMessage` | `The e-invoice breaks rule {{ rule }}: {{ message }}` | `FATAL_FINDING_ERROR`; also `{{ term }}`, `{{ location }}` |
| `moreFindingsMessage` | `The e-invoice breaks {{ count }} more rules.` | `MORE_FINDINGS_ERROR` |

`null` and `''` are valid (add `NotNull` / `NotBlank`). Messages never contain a file path; the library exception or the finding is attached as the violation's cause for logging. The constraint takes named arguments only, on every Symfony version.

## Console

```console
$ bin/console einvoice:inspect var/invoices/FV-2026-000123.xml
 ------------------- --------------------------
  Format              ubl_invoice
  Number              FV-2026/000123
  Type code           380
  Issue date          2027-01-15
  Due date            2027-01-29
  Seller              Vzorový dodávateľ s.r.o.
  Buyer               Vzorový odberateľ a.s.
  Currency            EUR
  Total without VAT   730.00
  VAT                 135.50
  Total with VAT      865.50
  Amount due          765.50
  Lines               2
  Attachments         1
 ------------------- --------------------------
```

For a PDF or ISDOCX a `Container` row follows `Format`. `--validate` adds the findings of the bundle's `Validator`, grouped by severity:

```console
$ bin/console einvoice:inspect invoice.xml --validate
 ...
Fatal (2)
---------

 * [BR-CO-15] The invoice total with VAT (BT-112) is 865.51, but total without VAT (BT-109) 730.00 + VAT (BT-110) 135.50 = 865.50.
 * [BR-CO-16] The amount due for payment (BT-115) is 765.50, but total with VAT (BT-112) 865.51 - paid (BT-113) 100.00 + rounding (BT-114) 0 = 765.51.

 [ERROR] Invalid: 2 fatal finding(s).
```

`--format=json` prints the same as JSON (snake_case keys, amounts as exact decimal strings, `validation` with `valid`, `fatal_count`, `warning_count` and `findings` when `--validate` is given; `{"error": "..."}` when the file cannot be read).

Exit code 1 when the file cannot be read, or with `--validate` when any finding is fatal; warnings alone exit 0. An unknown `--format` exits 2.

## Configuration reference

All optional. Output of `bin/console config:dump-reference martive_einvoice`, comments shortened:

```yaml
martive_einvoice:
    max_bytes:            20971520   # largest XML document the reader accepts
    max_container_bytes:  52428800   # largest PDF or ISDOCX; the XML inside is held to max_bytes
    writer:
        pretty_print:         false
    validation:
        preset:               peppol   # "peppol": Validator::default(); "en16931": Validator::en16931()
        sanity_rules:         false    # add Extra\SanityRules (MRT-…, warnings)
        sanity_max_days_ahead: 7       # MRT-001: how far in the future an issue date may lie

    # The keys at this level define the default client (all four of base_url,
    # client_id, client_secret, participant_id, or none). The service ids apply
    # to SapiClientFactory and are inherited by named clients.
    sapi:
        base_url:             null     # e.g. "https://provider.example/sapi"
        client_id:            null     # "%env(SAPI_CLIENT_ID)%"
        client_secret:        null     # "%env(SAPI_CLIENT_SECRET)%", never plain text
        participant_id:       null     # "0245:<DIČ>" or a bare DIČ
        http_client:          null     # default Psr\Http\Client\ClientInterface
        request_factory:      null     # default Psr\Http\Message\RequestFactoryInterface, else the PSR-18 client
        stream_factory:       null     # default Psr\Http\Message\StreamFactoryInterface, else the PSR-18 client
        clock:                null     # default Psr\Clock\ClockInterface, else the system clock
        token_store:          null     # default in memory, per process
        # SapiOptions:
        token_endpoint:       /auth/token   # a path below base_url, or an absolute https URL
        scope:                null
        extra_headers:        { }      # e.g. { X-Tenant: acme }
        token_refresh_margin_seconds: 60
        max_document_bytes:   20971520
        max_response_bytes:   67108864
        allow_insecure_http:  false    # only for a local mock server
        clients:
            # <name>: all four client keys required, every other key as above
            acme:
                base_url:         ~
                client_id:        ~
                client_secret:    ~
                participant_id:   ~
```

## Supported versions

| | Versions |
|---|---|
| PHP | 8.2 to 8.5 |
| Symfony | 6.4, 7.x, 8.x (8.x needs PHP 8.4 or newer) |

CI runs the tests on every supported PHP and Symfony 6.4 / 7.4 / 8 combination, plus a run with the lowest allowed dependencies.

## Licence

MIT. See [LICENSE](LICENSE).

---

Built by [Martive](https://martive.sk), the team behind Filetica.
