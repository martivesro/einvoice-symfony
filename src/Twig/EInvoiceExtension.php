<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Twig;

use Martive\EInvoice\Model\Invoice;
use Martive\EInvoice\Render\HtmlRenderer;
use Martive\EInvoice\Validation\ValidationReport;
use Martive\EInvoiceBundle\Render\HtmlRendererFactory;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig functions for the library's HTML view:
 *
 *     <style nonce="{{ csp_nonce('style') }}">{{ einvoice_stylesheet() }}</style>
 *     {{ einvoice_html(invoice) }}
 *     {{ einvoice_html(invoice, report, 'sk') }}
 *
 * einvoice_html() gives the fragment (one <article class="einvoice">) in
 * the current locale. The library escapes every value for its context, so
 * the fragment is returned as safe markup and Twig does not escape it a
 * second time. It holds no script, no inline style attribute and no
 * external resource, so it needs nothing from a Content-Security-Policy;
 * the style sheet is the one thing to allow, as a file of your own or an
 * inline <style> with your nonce or hash.
 */
final class EInvoiceExtension extends AbstractExtension
{
    public function __construct(
        private readonly HtmlRendererFactory $renderers,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('einvoice_html', $this->html(...), ['is_safe' => ['html']]),
            // Constant CSS from the library, scoped to .einvoice; no value from a document is in it.
            new TwigFunction('einvoice_stylesheet', HtmlRenderer::stylesheet(...), ['is_safe' => ['html', 'css']]),
        ];
    }

    /** The invoice as an HTML fragment, optionally with the findings of a validation report. */
    public function html(Invoice $invoice, ?ValidationReport $report = null, ?string $locale = null): string
    {
        return $this->renderers->create($locale)->renderFragment($invoice, $report);
    }
}
