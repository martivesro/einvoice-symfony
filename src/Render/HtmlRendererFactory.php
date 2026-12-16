<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Render;

use Martive\EInvoice\Render\HtmlRenderer;
use Martive\EInvoice\Render\Locale;
use Martive\EInvoice\Render\UnknownLocaleException;
use Martive\EInvoiceBundle\Locale\CurrentLocale;

/**
 * Gives the library's HtmlRenderer for the current locale (or a given one).
 * A locale without labels gets the English view: a page never fails because
 * a language is missing.
 *
 *     $html = $factory->create()->renderFragment($invoice);
 */
final readonly class HtmlRendererFactory
{
    public function __construct(
        private CurrentLocale $currentLocale,
        /** A directory of label files of your own (<locale>.php, see the library's src/Render/translations/en.php), searched first. */
        private ?string $labelsDirectory = null,
    ) {}

    /** @param ?string $locale "sk", "sk_SK", "sk-SK"; the current locale when null */
    public function create(?string $locale = null): HtmlRenderer
    {
        try {
            return new HtmlRenderer(Locale::load($locale ?? $this->currentLocale->get(), $this->labelsDirectory));
        } catch (UnknownLocaleException) {
            return new HtmlRenderer(Locale::load(Locale::DEFAULT, $this->labelsDirectory));
        }
    }
}
