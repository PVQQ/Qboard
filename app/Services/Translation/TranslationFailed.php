<?php

namespace App\Services\Translation;

use RuntimeException;

/** The translation service cannot be used at the moment. The message is for the owner of the site, in English. */
final class TranslationFailed extends RuntimeException
{
    /**
     * @param array<string, mixed> $values for the message
     * @param bool $partial whether the service may only have trouble with this text
     */
    public function __construct(
        string $message,
        public readonly array $values = [],
        public readonly string $detail = '',
        public readonly bool $partial = false,
    ) {
        parent::__construct($message);
    }

    /** The message in the language of the reader. A background job does not know it. */
    public static function text(string $message, array $values = [], string $detail = ''): string
    {
        return trim(__($message, $values) . ' ' . $detail);
    }
}
