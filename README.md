# einvoice-symfony

Symfony bundle for [martive/einvoice](https://github.com/martivesro/einvoice): read European e-invoices (EN 16931 / Peppol BIS Billing 3.0, UBL 2.1) as an autowirable service, and inspect a file from the console.

> **Status: early.** The core library is pre-1.0 and its API can still change; this bundle follows it. Reading works and is tested. Validation and building are not written yet.

## Install

```bash
composer require martive/einvoice-symfony
```

With Symfony Flex the bundle is enabled automatically. Without it, add it to `config/bundles.php`:

```php
return [
    // ...
    Martive\EInvoiceBundle\MartiveEInvoiceBundle::class => ['all' => true],
];
```

## Configuration

Optional. The default is shown:

```yaml
# config/packages/martive_einvoice.yaml
martive_einvoice:
    # Largest document, in bytes, the reader accepts (20 MB).
    # Larger input is refused with UnsafeXmlException before it is parsed.
    max_bytes: 20971520
```

## Usage

### In your services

`InvoiceReader` is a private service; type-hint it and autowiring does the rest.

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
            $invoice = $this->reader->read($bytes)->invoice;
        } catch (EInvoiceException $e) {
            // Unsafe, not XML, not an invoice, or an unreadable amount or date.
            return;
        }

        $invoice->number;           // "FV-2026/000123"
        $invoice->seller->name;     // "Vzorový dodávateľ s.r.o."
        $invoice->totals->payable;  // Brick\Math\BigDecimal, never a float
    }
}
```

What the reader returns, which exceptions it throws and the Slovak helpers are documented in the [core README](https://github.com/martivesro/einvoice).

### From the console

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

A file that cannot be read, or that the library refuses, gives an error message and exit code 1.

## Supported versions

| | Versions |
|---|---|
| PHP | 8.2 to 8.5 |
| Symfony | 6.4, 7.x, 8.x (8.x needs PHP 8.4 or newer) |

Every combination is tested in CI, plus a run with the lowest allowed dependencies.

## Licence

MIT. See [LICENSE](LICENSE).

---

Built by [Martive](https://martive.sk), the team behind Filetica.
