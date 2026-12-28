# einvoice-symfony

[![CI](https://github.com/martivesro/einvoice-symfony/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/martivesro/einvoice-symfony/actions/workflows/ci.yml)
[![Latest version](https://img.shields.io/packagist/v/martive/einvoice-symfony)](https://packagist.org/packages/martive/einvoice-symfony)
[![PHP version](https://img.shields.io/packagist/dependency-v/martive/einvoice-symfony/php)](https://packagist.org/packages/martive/einvoice-symfony)
[![Downloads](https://img.shields.io/packagist/dt/martive/einvoice-symfony)](https://packagist.org/packages/martive/einvoice-symfony)

Symfony bundle for [martive/einvoice](https://github.com/martivesro/einvoice): read, validate and write European e-invoices (EN 16931 / Peppol BIS Billing 3.0, UBL and CII, Factur-X) as autowirable services, show validation findings in the user's language, render an invoice as HTML (also from Twig), look up Peppol participants, check uploads with a validation constraint, inspect files from the console, and exchange documents with Slovak Peppol providers through SAPI-SK.

> **Status: early.** The core library is pre-1.0 and its API can still change; this bundle follows it. Everything below is tested, with the limits stated in each section: validation is the library's own implementation of the published rules (not the official Schematron), Factur-X writing is experimental, and the SAPI-SK client has **never been run against a real provider**.

Laravel users have [martive/einvoice-laravel](https://github.com/martivesro/einvoice-laravel), with the same features.

**Missing something? Just ask.** A country or a format is added to the core library: use its [country request](https://github.com/martivesro/einvoice/issues/new?template=country_request.yml) form or [open an issue there](https://github.com/martivesro/einvoice/issues/new). For anything about Symfony (a service, an option, a Symfony version), [open an issue here](https://github.com/martivesro/einvoice-symfony/issues/new). Never attach a real invoice: issues are public.

## Install

```bash
composer require martive/einvoice-symfony
```

It installs the core library, [martive/einvoice](https://packagist.org/packages/martive/einvoice) `^0.3`, with it. Symfony 6.4, 7.x or 8.x, PHP 8.2 to 8.5 ([Supported versions](#supported-versions)). Upgrading from 0.2: see [CHANGELOG.md](CHANGELOG.md#030---2026-12-28).

With Symfony Flex the bundle is enabled automatically. Without it, add it to `config/bundles.php`:

```php
return [
    // ...
    Martive\EInvoiceBundle\MartiveEInvoiceBundle::class => ['all' => true],
];
```

Try it on a file:

```console
$ bin/console einvoice:inspect invoice.xml --validate
```

Or in your code:

```php
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Validation\Validator;

final class InvoiceCheck
{
    public function __construct(
        private readonly InvoiceReader $reader,
        private readonly Validator $validator,
    ) {}

    /** @return list<string> one line per finding, e.g. "[BR-CO-15] The invoice total with VAT (BT-112) is 865.51, but …" */
    public function findings(string $bytes): array
    {
        $invoice = $this->reader->read($bytes)->invoice;

        return $this->validator->validate($invoice)->describe('en');
    }
}
```

Optional packages, for the features that need them:

| Feature | Packages |
|---|---|
| SAPI-SK client, `SapiClientFactory` and the Peppol lookup | a PSR-18 client and PSR-17 factories, e.g. `composer require symfony/http-client nyholm/psr7` |
| Checking the signatures of Peppol SMP answers | `ext-openssl` |
| A PSR-20 clock for token expiry (the system clock otherwise) | `symfony/clock` |
| `CacheTokenStore` (tokens shared between processes) | `symfony/cache` (FrameworkBundle already requires it) |
| The `EInvoice` validation constraint | `symfony/validator` |
| Messages and the HTML view in the request's locale | `symfony/translation` (without it: the request locale, else English) |
| The `einvoice_html()` and `einvoice_stylesheet()` Twig functions | `twig/twig` with `symfony/twig-bundle` |

## Services

Every service is private; type-hint the class and autowiring does the rest.

| Class | What it is |
|---|---|
| `Martive\EInvoice\Reader\InvoiceReader` | Reads UBL, CII, ISDOC 6.x, ISDOCX, and PDFs with an embedded invoice (Factur-X, ZUGFeRD 2, XRechnung, ISDOC.PDF). Limits from `max_bytes` and `max_container_bytes` |
| `Martive\EInvoice\Validation\Validator` | `Validator::default()` (or `en16931()`), plus the sanity rules if enabled, your tagged rule sets and your tagged country profiles |
| `Martive\EInvoice\Country\CountryProfiles` | The registry the validator uses: the library's profiles plus yours |
| `Martive\EInvoice\Writer\InvoiceWriter` | Writes UBL 2.1 Invoice / CreditNote, and CII with `Format::Cii` |
| `Martive\EInvoice\Writer\Pdf\FacturXWriter` | Turns a PDF/A into a Factur-X / ZUGFeRD hybrid (experimental) |
| `Martive\EInvoice\Validation\Messages\MessageTranslator` | Finding messages in other languages, with your own catalogues |
| `Martive\EInvoiceBundle\Locale\CurrentLocale` | The locale messages and the HTML view use: the translator's, else the request's, else `en` |
| `Martive\EInvoiceBundle\Render\HtmlRendererFactory` | The library's `HtmlRenderer` for the current locale, with the findings translated by the `MessageTranslator` service |
| `Martive\EInvoice\Peppol\Lookup\ParticipantLookup` | Can a participant receive over Peppol, and through which access point |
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
// $validator: the autowired Martive\EInvoice\Validation\Validator
$report = $validator->validate($invoice);
$report->isValid();   // false when any finding is fatal
$report->fatals();    // list<Finding>: ruleId, severity, message, term, location
$report->warnings();
```

By default this is the library's `Validator::default()`: the EN 16931 rules, the Peppol BIS Billing 3.0 rules, and the rules of the seller's country (BT-40) when a profile exists for it (built in: Belgium, Denmark, Germany, Slovakia). A document that claims XRechnung in BT-24 gets the XRechnung 3.0 rules instead of the Peppol rules, whatever the seller's country; the bundle's validator, built from its own `CountryProfiles` service, routes it the same way. With `validation.preset: en16931` it is `Validator::en16931()`: EN 16931 only, no Peppol and no country rules. `validation.sanity_rules: true` adds the library's own plausibility checks (`MRT-…`, warnings only).

Each finding has an English `message`; to show it in the user's language see [Messages in the user's language](#messages-in-the-users-language).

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
use Martive\EInvoice\Format;

// $writer: the autowired Martive\EInvoice\Writer\InvoiceWriter
$xml = $writer->write($invoice);              // UBL Invoice, or CreditNote for a credit note
$cii = $writer->write($invoice, Format::Cii); // UN/CEFACT CII D16B, EN 16931 syntax
```

Validate before writing: the writer writes the model as it is and never invents a value, so an incomplete model gives an incomplete document. An invoice without lines (Factur-X MINIMUM and BASIC WL) or with a payment means without a code is written to UBL as it is and is then not valid UBL (BR-16, BR-49); write such documents as CII. Where UBL needs a value EN 16931 defines, the writer derives it: a price discount next to a gross price (BT-148) is written as gross minus net price. The writer throws `UnwritableInvoiceException` instead of dropping a term the format has no place for, and for a gross price below the net price, which would need a negative discount (details in the core's [docs/formats.md](https://github.com/martivesro/einvoice/blob/main/docs/formats.md#writing-ubl-from-another-format)). Build invoices with the core's `Martive\EInvoice\Builder\InvoiceBuilder` (see the [core README](https://github.com/martivesro/einvoice#build-an-invoice)). `writer.pretty_print: true` indents the output. CII gets the invoice's own specification identifier (BT-24), else EN 16931; `writer.cii_guideline_id` writes another one into every CII document, for a CIUS or profile. UBL is not affected by it.

**Factur-X / ZUGFeRD** (experimental in the library: its API may change in a minor release). `FacturXWriter` embeds the invoice as CII into a PDF that is already PDF/A, and returns the hybrid:

```php
// $facturX: the autowired Martive\EInvoice\Writer\Pdf\FacturXWriter
$hybrid = $facturX->fromInvoice($pdfABytes, $invoice); // or fromXml($pdf, $ciiXml)
$hybrid->bytes; // the PDF
$hybrid->pdfA;  // "3B", ...
```

It refuses encrypted, signed and non-PDF/A input (`UnsupportedPdfException`). `facturx.allow_non_pdf_a: true` writes a hybrid from any PDF, which is then not a conformant Factur-X file. The largest PDF it takes is `max_container_bytes`; it uses `Psr\Clock\ClockInterface` when one is registered.

> Written documents are checked by the library's own validator, in the core's test suite against the UBL 2.1 and CII D16B schemas, and by the core's `bin/oracle` with the official Schematron ([details](https://github.com/martivesro/einvoice#build-an-invoice)). They have not been sent through a real provider yet.

## Messages in the user's language

Every finding of the library's rules carries its message as a key and parameters (`Finding::$messageKey`, `$parameters`) next to the English text. The `MessageTranslator` service puts it into another language: the library has English (`en`), Czech (`cs`), Danish (`da`), German (`de`) and Slovak (`sk`) for every rule (EN 16931, Peppol, the `MRT-` checks and the Slovak, Danish and German rules, XRechnung included). A regional locale uses its language (`de_AT` is German), and anything without a translation stays English (see the core's [docs/messages.md](https://github.com/martivesro/einvoice/blob/main/docs/messages.md)).

```php
// $messages: the autowired Martive\EInvoice\Validation\Messages\MessageTranslator
// $locale:   the autowired Martive\EInvoiceBundle\Locale\CurrentLocale
foreach ($report as $finding) {
    $messages->translate($finding, $locale->get());  // the message
    $messages->describe($finding, $locale->get());   // "[BR-CO-15] …", with the location
}
$report->messages($locale->get(), $messages);        // list<string>
```

`CurrentLocale::get()` is the translator's locale (Symfony sets it from the request), else the current request's locale, else `en`. In a console command it is `framework.default_locale`. The `EInvoice` constraint, `einvoice:inspect`, `HtmlRendererFactory` and the `einvoice_html()` Twig function use it.

Add a language or reword a message with catalogue directories of your own: one `<locale>.php` file per locale (`de.php`, `pt_BR.php`, `de-AT.php`), returning `key => template`. They are added on top of the library's in the order given; a later directory wins where two have a key. They also apply to the findings in the [HTML view](#html-view). Only the files named after a locale are read; other `.php` files in the directory are ignored. A catalogue file must be nothing but `return ['key' => 'template', …];` with constant strings (joined with `.` if you like), optionally after `declare(strict_types=1);` and comments. It is checked before it is included: a file with any other code (a function call, a constant, `array()`, a variable) is never run, and using the `MessageTranslator` then throws the core's `MessageException`.

```yaml
martive_einvoice:
    messages:
        catalogue_dirs: ['%kernel.project_dir%/translations/einvoice']
```

```php
// translations/einvoice/de.php
return [
    'BR-CO-15' => 'Der Gesamtbetrag mit Umsatzsteuer (BT-112) ist {total}, erwartet {expected}.',
];
```

The files are read when the service is first used, not when the container is built.

## HTML view

The library's `HtmlRenderer` shows an invoice as a self-contained HTML page or as a fragment to embed, optionally with the validation findings. Every value is escaped for its context; the output has no script, no inline style attribute and no external resource. `HtmlRendererFactory` gives it in the current locale: labels in English, Czech, Danish, German and Slovak (a regional locale uses its language; any other locale gets English labels), and the findings of a report in the same language, through the bundle's `MessageTranslator` service, so your [catalogue directories](#messages-in-the-users-language) apply too (a finding without a translation stays English):

```php
// $renderers: the autowired Martive\EInvoiceBundle\Render\HtmlRendererFactory
$page = $renderers->create()->render($invoice, $report);        // a complete page with its own CSP
$fragment = $renderers->create('sk')->renderFragment($invoice); // <article class="einvoice">
```

`html.labels_dir` names a directory of label files of your own (`<locale>.php`, the keys of the library's `src/Render/translations/en.php`; include `'@lang' => 'fr'`), searched before the built-in ones. A label file is read under the same rule as a catalogue file: nothing but a plain array, else `create()` throws the core's `UnknownLocaleException` and the file is never run.

**Twig.** With Twig installed, two functions:

```twig
<style nonce="{{ csp_nonce('style') }}">{{ einvoice_stylesheet() }}</style>

{{ einvoice_html(invoice) }}
{{ einvoice_html(invoice, report, 'sk') }}
```

`einvoice_html()` returns the fragment as safe markup: it is escaped once, by the library, and Twig does not escape it again. It needs nothing from your Content-Security-Policy. `einvoice_stylesheet()` is the library's CSS, scoped to `.einvoice`; serve it as a file of your own or inline with your CSP nonce or hash (`csp_nonce()` above is NelmioSecurityBundle's; use whatever your application has). The full page from `render()` carries its own CSP in a `<meta>` tag and is meant to be served on its own, not inside a template.

## Peppol participant lookup

`ParticipantLookup` answers *can this participant receive this document type over Peppol, and through which access point?* the way a sending access point does: an SML lookup (DNS U-NAPTR) for the participant's SMP, then the SMP over HTTPS, with the SMP's XML signature checked. Details, limits and what was verified: the core's [docs/peppol-lookup.md](https://github.com/martivesro/einvoice/blob/main/docs/peppol-lookup.md).

```php
// $peppol: the autowired Martive\EInvoice\Peppol\Lookup\ParticipantLookup
$peppol->isRegistered('0245:2020798351');   // DNS only
$peppol->canReceive('0245:2020798351');     // BIS Billing 3.0 invoice, active AS4 endpoint
$endpoint = $peppol->endpoint('0245:2020798351');
$endpoint?->address;                        // the access point URL
```

```yaml
martive_einvoice:
    peppol_lookup:
        network: production            # or test
        trust_anchors:                 # root CA and SMP CA of the network, from OpenPeppol
            - '%kernel.project_dir%/config/peppol/root-g3.pem'
            - '%kernel.project_dir%/config/peppol/smp-ca-g3.pem'
        require_trusted_signature: true
        cache: cache.app               # a PSR-6 pool, or a LookupCache service
        http_client: peppol.psr18      # see below
```

- **Nothing happens at container build.** The trust anchor files are read when the service is created, that is when the first service that needs it is built. DNS and the SMP are asked only when you call one of its methods. It needs no configuration to be autowired.
- **Signatures.** Without `trust_anchors` a signature is still checked, but against the certificate in the answer only (`SignatureStatus::SignerNotChecked`): anyone could have made it. Production code that acts on an endpoint should give the anchors and set `require_trusted_signature: true`. The library does not ship the Peppol certificates; get them from OpenPeppol and check their fingerprints. `require_trusted_signature` without `trust_anchors` is a configuration error. Without `ext-openssl` signatures are reported as not verified.
- **DNS.** `dns_resolver: native` (default) uses PHP's `dns_get_record()`. `doh` uses DNS over HTTPS (`doh_endpoint`, Cloudflare by default; Google's `https://dns.google/resolve` works too) through the HTTP client below, and `require_dnssec: true` refuses answers the resolver did not validate; the resolver learns which participants you look up. Any other value is the id of a service implementing `Martive\EInvoice\Peppol\Lookup\Dns\DnsResolver`.
- **HTTP.** The PSR-18 client and PSR-17 request factory are found as for SAPI-SK: `http_client` / `request_factory`, else the services registered under the PSR interfaces. The lookup must see an SMP's HTTP redirect to refuse it, so give it a client that does not follow redirects and has a timeout, for example a scoped client:

  ```yaml
  framework:
      http_client:
          scoped_clients:
              peppol.client: { scope: '^https://', max_redirects: 0, timeout: 10 }
  services:
      peppol.psr18:
          class: Symfony\Component\HttpClient\Psr18Client
          arguments: ['@peppol.client']
  ```

  Without any HTTP client the application still compiles; using the lookup then fails with a message naming the packages to install.
- **Cache.** `cache` names a PSR-6 pool (wrapped in `Martive\EInvoiceBundle\Peppol\CacheLookupCache`) or a service implementing the core's `LookupCache`; answers stay `cache_ttl` seconds. Signatures are checked again on every read. After a failed delivery, look up again without the cache.

## SAPI-SK (Slovak Peppol providers)

> **Status: built from the public specification only.** The core's client implements SAPI-SK 1.0.0 as published in the official OpenAPI document. It is tested against fakes: in-process and over HTTP against a fake provider in the core, with a fake HTTP client in this bundle. **It has not been run against any real provider.** Reports from real use are welcome.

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

**Reading does not acknowledge.** Listing and fetching leave a document untouched; only `acknowledge()` tells the provider it was handed over. Acknowledge after storing it. Sending, errors and the rest of the client are described in the [core README](https://github.com/martivesro/einvoice#send-and-receive-through-a-slovak-provider-sapi-sk).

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

final class InboxReader
{
    public function __construct(private readonly SapiClient $sapi) {}
}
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
use Martive\EInvoice\Country\Sk\Sapi\SapiClient;

final class AcmeInboxReader
{
    public function __construct(private readonly SapiClient $acmeSapiClient) {}
}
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
| `findingMessage` | `The e-invoice breaks rule {{ rule }}: {{ message }}` | `FATAL_FINDING_ERROR`; also `{{ term }}`, `{{ location }}`, `{{ message_key }}` |
| `moreFindingsMessage` | `The e-invoice breaks {{ count }} more rules.` | `MORE_FINDINGS_ERROR` |

`{{ message }}` and `{{ location }}` are in the [current locale](#messages-in-the-users-language), English where there is no translation; `{{ message_key }}` is the message's key in the library's catalogues (empty for a finding without one), for translating it yourself. `null` and `''` are valid (add `NotNull` / `NotBlank`). Messages never contain a file path; the library exception or the finding is attached as the violation's cause for logging. The constraint takes named arguments only, on every Symfony version.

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

 * [BR-CO-16] The amount due for payment (BT-115) is 765.50, but total with VAT (BT-112) 865.51 - paid (BT-113) 100.00 + rounding (BT-114) 0 does not give it.
 * [BR-CO-15] The invoice total with VAT (BT-112) is 865.51, but total without VAT (BT-109) 730.00 + VAT (BT-110) 135.50 = 865.50.

 [ERROR] Invalid: 2 fatal finding(s).
```

`--format=json` prints the same as JSON (snake_case keys, amounts as exact decimal strings, `validation` with `valid`, `fatal_count`, `warning_count` and `findings` when `--validate` is given; `{"error": "..."}` when the file cannot be read). Each finding has `rule_id`, `severity`, `message`, `term`, `location` and `message_key`.

Findings are printed in the [current locale](#messages-in-the-users-language), which in a console command is `framework.default_locale`; `--locale=de` (or `cs`, `da`, `en`, `sk`, `sk_SK`, …) picks another; a language without a translation gives English. Scripts that compare messages should pass `--locale=en`, or better read `message_key`.

Exit code 1 when the file cannot be read, or with `--validate` when any finding is fatal; warnings alone exit 0. An unknown `--format` exits 2. (The core's `vendor/bin/einvoice` exits 2 for an unreadable file.)

## Configuration reference

All optional. Output of `bin/console config:dump-reference martive_einvoice`, comments shortened:

```yaml
martive_einvoice:
    max_bytes:            20971520   # largest XML document the reader accepts
    max_container_bytes:  52428800   # largest PDF or ISDOCX; the XML inside is held to max_bytes
    writer:
        pretty_print:         false
        cii_guideline_id:     null     # BT-24 written into CII; null: the invoice's own, else EN 16931
    facturx:                           # FacturXWriter (experimental)
        allow_non_pdf_a:      false    # also from a non-PDF/A PDF; the result is not conformant Factur-X
    messages:
        catalogue_dirs:       []       # your own <locale>.php catalogues, on top of the library's
    html:
        labels_dir:           null     # your own label files for the HTML view, searched first
    peppol_lookup:
        network:              production   # or test
        dns_resolver:         native       # native, doh, or the id of a DnsResolver service
        doh_endpoint:         https://cloudflare-dns.com/dns-query
        require_dnssec:       false        # with doh
        trust_anchors:        []           # PEM/DER files: root CA and SMP CA of the network
        require_trusted_signature: false   # needs trust_anchors
        cache:                null         # a PSR-6 pool (e.g. cache.app) or a LookupCache service
        cache_ttl:            3600
        max_response_bytes:   5242880
        sml_zone:             null         # a private SML instead of the network's
        http_client:          null         # default Psr\Http\Client\ClientInterface
        request_factory:      null         # default Psr\Http\Message\RequestFactoryInterface, else the PSR-18 client
        clock:                null         # default Psr\Clock\ClockInterface, else the system clock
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
| martive/einvoice | 0.3.x (bundle 0.3); 0.2.x needs bundle 0.2, 0.1.x bundle 0.1 |
| Twig (optional) | 3.12 or newer |

CI runs the tests on every supported PHP and Symfony 6.4 / 7.4 / 8 combination, plus a run with the lowest allowed dependencies.

## Licence

MIT. See [LICENSE](LICENSE).

---

Built by [Martive](https://martive.sk), the team behind Filetica.
