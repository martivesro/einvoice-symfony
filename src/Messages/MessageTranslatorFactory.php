<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Messages;

use Martive\EInvoice\Validation\Messages\Catalogue;
use Martive\EInvoice\Validation\Messages\MessageTranslator;

/**
 * Builds the MessageTranslator service: the library's catalogues, then the
 * configured directories in order (a later one wins where two have a key).
 * Used by the container only; the files are read when the service is
 * first used, not when the container is built.
 *
 * @internal
 */
final class MessageTranslatorFactory
{
    /** @param list<string> $directories each holds one <locale>.php file per locale, a plain array of key => template (Catalogue::fromDirectory()) */
    public static function create(array $directories): MessageTranslator
    {
        $translator = new MessageTranslator();
        foreach ($directories as $directory) {
            $translator = $translator->with(Catalogue::fromDirectory($directory));
        }

        return $translator;
    }
}
