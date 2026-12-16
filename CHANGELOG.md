# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

[Unreleased]: https://github.com/martivesro/einvoice-symfony/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/martivesro/einvoice-symfony/releases/tag/v0.1.0
