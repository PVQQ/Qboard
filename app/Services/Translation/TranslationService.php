<?php

namespace App\Services\Translation;

use App\Jobs\TranslateJob;
use App\Models\Knowledge;
use App\Models\Page;
use App\Models\Translation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/** Keeps the translations of articles and pages up to date and gives them to members. */
final class TranslationService
{
    /** The languages of the member theme. */
    public const LANGUAGES = ['zh-CN', 'zh-TW', 'en-US', 'ja-JP', 'ko-KR', 'vi-VN', 'fa-IR', 'ru-RU'];
    private const PROBLEM = 'translation_problem';
    private const MEMBERS_ONLY = '/<!--access (?:start|end)-->/';

    /** @return list<string> the languages that texts are translated into */
    public function languages(): array
    {
        $chosen = admin_setting('translation_languages');

        return $chosen === null ? self::LANGUAGES
            : array_values(array_intersect(self::LANGUAGES, explode(',', (string) $chosen)));
    }

    /** Starts the translation of everything that is missing or outdated. */
    public function start(): void
    {
        if (TranslationEngine::fromSettings()) {
            TranslateJob::dispatch();
        }
    }

    /** Why the last attempt failed. The scheduler tries again when this is over. */
    public function problem(): ?string
    {
        return Cache::get(self::PROBLEM);
    }

    public function forgetProblem(): void
    {
        Cache::forget(self::PROBLEM);
    }

    /** @return bool whether there is more to do */
    public function run(int $seconds): bool
    {
        $engine = TranslationEngine::fromSettings();
        if (!$engine || $this->problem() !== null) {
            return false;
        }
        $end = microtime(true) + $seconds;
        foreach ($this->pending() as [$source, $language]) {
            try {
                if (!$this->translate($engine, $source, $language, $end)) {
                    return true;
                }
            } catch (TranslationFailed $e) {
                Cache::put(self::PROBLEM, $e->getMessage(), now()->addMinutes(30));

                return false;
            }
        }

        return false;
    }

    /** @return list<array{TranslationSource, string}> */
    public function pending(): array
    {
        $rows = Translation::query()->get(['type', 'item', 'language', 'source_hash', 'edited'])
            ->keyBy(fn (Translation $row) => implode("\n", [$row->type, $row->item, $row->language]));
        $pending = [];
        foreach ($this->sources() as $source) {
            foreach ($this->languages() as $language) {
                $row = $rows->get($source->key($language));
                if ($language !== $source->language && !$row?->edited && $row?->source_hash !== $source->hash()) {
                    $pending[] = [$source, $language];
                }
            }
        }

        return $pending;
    }

    /** @return list<TranslationSource> the texts that members can see, with the latest first */
    private function sources(): array
    {
        $articles = Knowledge::query()->where('translate', true)->where('show', true)->latest('updated_at')->get();

        return [
            ...$articles->sortBy('id')->uniqueStrict('category')->map(TranslationSource::category(...)),
            ...Page::query()->where('translate', true)->where('show', true)->get()->map(TranslationSource::page(...)),
            ...$articles->map(TranslationSource::article(...)),
        ];
    }

    /** @return bool whether the translation is complete */
    private function translate(TranslationEngine $engine, TranslationSource $source, string $language, float $end): bool
    {
        $documents = ['title' => TranslatableDocument::plain($source->fields['title'])];
        if (isset($source->fields['body'])) {
            $documents['body'] = TranslatableDocument::markdown($source->fields['body']);
        }
        $parts = array_unique(array_merge(...array_values(array_map(static fn ($document) => $document->parts(), $documents))));
        $names = array_combine($parts, array_map(static fn (string $part) => md5($source->language . $part), $parts));

        $row = Translation::firstOrNew(['type' => $source->type, 'item' => $source->item, 'language' => $language]);
        $done = array_intersect_key($row->segments ?? [], array_flip($names));
        // False: a language model lost track of a list with this part, so it goes alone. Null: that did not help either.
        while ($chunk = self::chunk($parts, static fn (string $part) => array_key_exists($names[$part], $done) ? $done[$names[$part]] : true)) {
            if (microtime(true) >= $end) {
                return false;
            }
            $answers = $engine->translate($chunk, $source->language, $language);
            foreach ($chunk as $index => $part) {
                $done[$names[$part]] = $answers[$index] ?? (count($chunk) > 1 ? false : null);
            }
            // A later run goes on from here.
            $row->fill(['segments' => $done])->save();
        }

        $fields = [];
        $failed = 0;
        $answers = array_filter(array_map(static fn (string $name) => $done[$name] ?? null, $names), is_string(...));
        foreach ($documents as $field => $document) {
            [$fields[$field], $lost] = $document->translate($answers);
            $failed += $lost;
        }
        // An edit that was saved in the meantime wins.
        if (!Translation::query()->whereKey($row->id)->value('edited')) {
            $row->fill(['fields' => $fields, 'segments' => $done, 'source_hash' => $source->hash(), 'failed' => $failed])->save();
        }

        return true;
    }

    /**
     * @param list<string> $parts
     * @param callable(string): mixed $state true for a part that is missing, false for one that goes alone
     * @return list<string> the parts for the next request
     */
    private static function chunk(array $parts, callable $state): array
    {
        $chunk = [];
        $length = 0;
        foreach ($parts as $part) {
            if ($state($part) === false) {
                return $chunk ?: [$part];
            }
            if ($state($part) === true) {
                $length += mb_strlen($part);
                if ($chunk && $length > 4000) {
                    break;
                }
                $chunk[] = $part;
                if (count($chunk) === 40) {
                    break;
                }
            }
        }

        return $chunk;
    }

    /**
     * The texts in the language of a member. Where a translation is missing, the original stays.
     * A translation of an older version is only used while a new one is on its way.
     *
     * @param list<TranslationSource> $sources
     * @return Collection<string, Translation> by the key of the source
     */
    public function find(array $sources, string $language): Collection
    {
        $renewed = TranslationEngine::fromSettings() && in_array($language, $this->languages(), true);
        $rows = Translation::query()->where('language', $language)->whereNotNull('fields')
            ->whereIn('item', array_column($sources, 'item'))
            ->get(['type', 'item', 'language', 'fields', 'source_hash', 'edited'])
            ->keyBy(fn (Translation $row) => implode("\n", [$row->type, $row->item, $row->language]));
        $found = collect();
        foreach ($sources as $source) {
            $row = $source->language === $language ? null : $rows->get($source->key($language));
            if ($row && ($renewed || $row->edited || $row->source_hash === $source->hash()) && self::sameAccess($source->fields['body'] ?? '', $row->fields['body'] ?? '')) {
                $found->put($source->key($language), $row);
            }
        }

        return $found;
    }

    /** An older translation must not show what the original now shows only to members with a subscription. */
    public static function sameAccess(string $original, string $translation): bool
    {
        preg_match_all(self::MEMBERS_ONLY, $original, $wanted);
        preg_match_all(self::MEMBERS_ONLY, $translation, $found);

        return $wanted === $found;
    }
}
