# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.3.0] - 2026-12-28

For `martive/einvoice` 0.3. PHP 8.2 to 8.5, Symfony 6.4, 7.x and 8.x.

### Added

- The HTML view (`HtmlRendererFactory` and the `einvoice_html()` Twig function) shows the findings of a report in the view's language, through the bundle's `MessageTranslator` service, so the catalogues of `messages.catalogue_dirs` apply too. A finding without a translation stays English.
- From the core 0.3: finding messages in Czech (`cs`), Danish (`da`) and German (`de`) for every rule, and labels of the HTML view in those languages. With English and Slovak, every rule and every label now has five languages.
- Tests for a German view with translated findings, Danish findings without a catalogue of the application, the application's catalogue in the view, and catalogue and label files that are refused.

### Changed

- Requires `martive/einvoice` `^0.3` (was `^0.2`); branch alias `0.3.x-dev`.
- Findings in the HTML view were always English; they are now in the view's language. Applications whose locale is `cs`, `da` or `de` also get the `EInvoice` constraint's `{{ message }}` and `{{ location }}`, the findings of `einvoice:inspect` (text and JSON) and the labels of the view in that language, where they were English. To do: nothing, unless you need English whatever the locale: pass `'en'` to `HtmlRendererFactory::create()` or `einvoice_html()`, run the command with `--locale=en`, or read `message_key` (constraint: `{{ message_key }}`) instead of the text.
- `HtmlRendererFactory::create()` no longer catches `UnknownLocaleException`: the core's `Locale::load()` now falls back from a locale to its language to English itself (`de_AT` → `de` → `en`). It throws that exception only when a label file of `html.labels_dir` is not a plain array of labels. The constructor takes a third, optional argument, the `MessageTranslator` (the core's built-in catalogues when null); only relevant if you construct it yourself.
- Catalogue directories (`messages.catalogue_dirs`) and the label directory (`html.labels_dir`) are read by the core's stricter rules: only the files named after a locale (`de.php`, `pt_BR.php`, `de-AT.php`) are read, other `.php` files are ignored, and a file named after a locale must be nothing but `return ['key' => 'template', …];` with constant strings, optionally after `declare(strict_types=1);` and comments. A file with any other code (a function call, a constant, `array()`, a variable) is never run: the `MessageTranslator` service then throws `MessageException` when it is created, `HtmlRendererFactory::create()` throws `UnknownLocaleException`. To do: rewrite such files as plain arrays.
- From the core 0.3, which this release brings in (see its [CHANGELOG](https://github.com/martivesro/einvoice/blob/main/CHANGELOG.md)):
  - The `InvoiceWriter` service refuses a line whose gross price (BT-148) is below its net price with `UnwritableInvoiceException`, where it wrote UBL without the price discount's amount. A gross price without a discount, as models read from CII and Factur-X often have, is now written with the discount EN 16931 implies (gross − net, usually `0.00`), so that UBL is schema-valid. To do: if you write invoices from data you do not control, handle `UnwritableInvoiceException` (you already should for the other cases).
  - An invoice without lines (Factur-X MINIMUM, BASIC WL) or a payment means without a code is written to UBL as it is and is then not valid UBL; the validator reports BR-16 or BR-49. Write such documents as CII. This was already so; it is now documented and tested in the core.
  - The ISDOC reader gives an alternate bank account payment means code 42, so BR-49 no longer fires for it.
  - BR-CO-14 and BR-CO-15 no longer report CII invoices without a VAT total (BT-110) when no VAT is due.

## [0.2.0] - 2026-12-17

For `martive/einvoice` 0.2. PHP 8.2 to 8.5, Symfony 6.4, 7.x and 8.x.

### Added

- `ParticipantLookup` service (Peppol SML/SMP participant lookup), configured under `peppol_lookup`: `network` (`production`, `test`), `dns_resolver` (`native`, `doh` with `doh_endpoint` and `require_dnssec`, or the id of a `DnsResolver` service), `trust_anchors` (PEM/DER file paths), `require_trusted_signature` (a configuration error without `trust_anchors`), `cache` (a PSR-6 pool such as `cache.app`, or a `LookupCache` service) with `cache_ttl`, `max_response_bytes`, `sml_zone`, and the service ids `http_client`, `request_factory` and `clock`, found as for SAPI-SK. Nothing is read or looked up until the service is used; without an HTTP client only using it fails, with an install hint.
- `Peppol\CacheLookupCache`: the core's `LookupCache` on a PSR-6 cache pool.
- `MessageTranslator` service: the core's translator, with the catalogue directories of `messages.catalogue_dirs` added on top.
- `Locale\CurrentLocale` service: the translator's locale, else the request's, else `en`.
- The `EInvoice` constraint gives `{{ message }}` and `{{ location }}` in the current locale and has a new parameter `{{ message_key }}`.
- `einvoice:inspect`: findings in the current locale, a `--locale` option, and `message_key` in each finding of the JSON output.
- `InvoiceWriter` writes CII with `write($invoice, Format::Cii)`; option `writer.cii_guideline_id` (the BT-24 written into CII).
- `FacturXWriter` service (experimental in the core); option `facturx.allow_non_pdf_a`; the largest PDF is `max_container_bytes`; a registered PSR-20 clock is used.
- `Render\HtmlRendererFactory` service: the core's `HtmlRenderer` for the current locale or a given one, English for a locale without labels; option `html.labels_dir`.
- Twig functions `einvoice_html(invoice, report = null, locale = null)` (the HTML fragment, escaped once by the library and returned as safe markup) and `einvoice_stylesheet()`, registered when Twig is installed.
- Tests that a document claiming XRechnung gets the XRechnung rules, not the Peppol rules, from the bundle's validator, exactly as from `Validator::default()`.

### Changed

- Requires `martive/einvoice` `^0.2` (was `^0.1`); branch alias `0.2.x-dev`.
- The `EInvoice` constraint's `{{ message }}` and `{{ location }}`, and the findings printed by `einvoice:inspect` (text, and the JSON `message` and `location`), are now in the current locale: the translator's (the request's), in a console command `framework.default_locale`. With `en`, or any locale without a catalogue, they are English and unchanged. To do: nothing, unless you need English whatever the locale: run the command with `--locale=en`, or read `message_key` (constraint: `{{ message_key }}`) instead of the text.
- The constructors of `EInvoiceValidator` and `InspectCommand` take two more optional arguments (`MessageTranslator`, `CurrentLocale`); without them messages stay English. Only relevant if you construct them yourself.
- From the core 0.2, which this release brings in (see its [CHANGELOG](https://github.com/martivesro/einvoice/blob/main/CHANGELOG.md)):
  - Danish and German sellers now get their country's rules by default, as Slovak ones already did (DK-R-*, and DE-R-* when seller and buyer are both German); Belgian sellers get no new finding. The `CountryProfiles` service now holds `SK`, `BE`, `DK` and `DE`. To keep the previous behaviour, register a `CountryProfile` of your own for `DK` and `DE` (tagged `martive_einvoice.country_profile`) whose rule set yields nothing: it replaces the built-in one.
  - A document that claims XRechnung in BT-24 gets the XRechnung 3.0 rules instead of the Peppol BIS Billing rules, whatever the seller's country. The bundle's validator does this too; nothing to do.
  - A UBL note that starts with `#CODE#` is read as a subject code (`Invoice::noteSubjectCode()`) and the text after it. If you parsed the code out of `$notes`, read `noteSubjectCode()` instead.
  - The payment terms (BT-20) keep a trailing line break. Trim `$paymentTerms` before display if needed.
  - CII documents with an additional referenced document of type 50 now have a tender or lot reference (BT-17).

## [0.1.0] - 2026-12-16

First release. Requires `martive/einvoice` `^0.1` from Packagist.

### Added

- `InvoiceReader` service, reading UBL, CII, ISDOC 6.x, ISDOCX and PDFs with an embedded invoice; options `max_bytes` and `max_container_bytes`.
- `Validator` service: `Validator::default()` by default, `Validator::en16931()` with `validation.preset: en16931`; `validation.sanity_rules` and `validation.sanity_max_days_ahead` add the library's sanity rules.
- `CountryProfiles` service: the library's profiles plus every service tagged `martive_einvoice.country_profile` (autoconfigured for `CountryProfile`).
- Services tagged `martive_einvoice.rule_set` (autoconfigured for `RuleSet`) are appended to the validator, except a country's rule set (`CountryRules::isCountryOnly()`, i.e. it implements `CountryRuleSet`), which only its profile runs.
- `InvoiceWriter` service; option `writer.pretty_print`.
- `SapiClientFactory` service around the core's `SapiClientFactory`, building SAPI-SK clients at runtime from a base URL, credentials and a participant (`create()`, `createWithSecret()`), for applications with one set of credentials per customer.
- SAPI-SK clients from configuration: one default client (autowired as `SapiClient`) and named clients (autowired as `SapiClient $<name>SapiClient`), with every `SapiOptions` setting and configurable HTTP client, PSR-17 factories, clock and token store. The container fails to compile, naming the packages to install, when a configured client has no PSR-18 client or PSR-17 factory.
- `CacheTokenStore`, a `TokenStore` on a PSR-6 cache pool, to share SAPI-SK access tokens between processes.
- `EInvoice` validation constraint for strings and files (`\SplFileInfo`, `UploadedFile`), when symfony/validator is installed: options `validate`, `maxFindings` and one message and error code per reader exception and for findings.
- `einvoice:inspect` console command, printing a summary of a file; `--validate` lists the findings and fails on a fatal one; `--format=json` prints a machine-readable summary.

[Unreleased]: https://github.com/martivesro/einvoice-symfony/compare/v0.3.0...HEAD
[0.3.0]: https://github.com/martivesro/einvoice-symfony/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/martivesro/einvoice-symfony/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/martivesro/einvoice-symfony/releases/tag/v0.1.0
