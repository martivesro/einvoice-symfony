<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Martive\EInvoice\Validation\Messages\MessageTranslator;
use Martive\EInvoice\Writer\Pdf\FacturXWriter;
use Martive\EInvoiceBundle\Locale\CurrentLocale;
use Martive\EInvoiceBundle\Render\HtmlRendererFactory;

/** A stand-in for an application service that type-hints the services added for core 0.2 (all but the Peppol lookup). */
final readonly class FeaturesHolder
{
    public function __construct(
        public CurrentLocale $currentLocale,
        public MessageTranslator $messages,
        public HtmlRendererFactory $htmlRenderers,
        public FacturXWriter $facturX,
    ) {}
}
