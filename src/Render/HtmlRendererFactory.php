<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Render;

use Martive\EInvoice\Render\HtmlRenderer;
use Martive\EInvoice\Render\Locale;
use Martive\EInvoice\Render\UnknownLocaleException;
use Martive\EInvoice\Validation\Messages\MessageTranslator;
use Martive\EInvoiceBundle\Locale\CurrentLocale;

/**
 * Gives the library's HtmlRenderer for the current locale (or a given one):
 * its labels in that language, and the findings of a report through the
 * bundle's MessageTranslator, so the application's catalogues apply too.
 * A locale without labels gets English labels and a finding without a
 * translation stays English (Locale::load() and MessageTranslator fall back
 * from "de_AT" to "de" to "en"): a page never fails because a language is
 * missing.
 *
 *     $html = $factory->create()->renderFragment($invoice, $report);
 */
final readonly class HtmlRendererFactory
{
    public function __construct(
        private CurrentLocale $currentLocale,
        /** A directory of label files of your own (<locale>.php, see the library's src/Render/translations/en.php), searched first. */
        private ?string $labelsDirectory = null,
        /** Translates the findings in the view; the library's built-in catalogues when null. */
        private ?MessageTranslator $messages = null,
    ) {}

    /**
     * @param ?string $locale "sk", "sk_SK", "sk-SK"; the current locale when null
     *
     * @throws UnknownLocaleException a label file in the labels directory is not a plain array of labels
     */
    public function create(?string $locale = null): HtmlRenderer
    {
        return new HtmlRenderer(Locale::load($locale ?? $this->currentLocale->get(), $this->labelsDirectory), $this->messages);
    }
}
