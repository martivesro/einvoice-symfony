<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Locale;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\LocaleAwareInterface;

/**
 * The locale validation messages and the HTML view are given in: the
 * translator's locale (which Symfony sets from the request), else the
 * current request's locale, else English.
 *
 * In a console command there is no request: the translator's locale is
 * then framework.default_locale.
 */
final readonly class CurrentLocale
{
    public const FALLBACK = 'en';

    public function __construct(
        /** The "translator" service, when symfony/translation (or the identity translator) is there. */
        private ?LocaleAwareInterface $translator = null,
        private ?RequestStack $requestStack = null,
    ) {}

    public function get(): string
    {
        $locale = $this->translator?->getLocale();
        if ($locale === null || $locale === '') {
            $locale = $this->requestStack?->getCurrentRequest()?->getLocale();
        }

        return $locale === null || $locale === '' ? self::FALLBACK : $locale;
    }
}
