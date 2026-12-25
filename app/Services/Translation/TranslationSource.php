<?php

namespace App\Services\Translation;

use App\Models\Knowledge;
use App\Models\Page;

/** A text that is written once and shown in every language. */
final class TranslationSource
{
    /** @param array{title: string, body?: string} $fields */
    private function __construct(
        public readonly string $type,
        public readonly string $item,
        public readonly string $language,
        public readonly array $fields,
    ) {
    }

    public static function article(Knowledge $article): self
    {
        return new self('article', (string) $article->id, $article->language, $article->only(['title', 'body']));
    }

    /** Articles share the translation of their category, so that they stay in one group. */
    public static function category(Knowledge $article): self
    {
        // Some databases take "Windows" and "windows" for the same key.
        return new self('category', md5($article->category), $article->language, ['title' => $article->category]);
    }

    public static function page(Page $page): self
    {
        return new self('page', $page->slug, $page->language, $page->only(['title', 'body']));
    }

    public function key(string $language): string
    {
        return implode("\n", [$this->type, $this->item, $language]);
    }

    public function hash(): string
    {
        return hash('sha256', json_encode([$this->language, $this->fields], JSON_THROW_ON_ERROR));
    }
}
