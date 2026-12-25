<?php

namespace App\Services\Translation;

use App\Jobs\TranslateJob;
use App\Models\Knowledge;
use App\Models\Page;
use App\Models\Translation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Keeps the translations of articles and pages up to date and gives them to members. */
final class TranslationService
{
    /** The languages of the member theme. */
    public const LANGUAGES = ['zh-CN', 'zh-TW', 'en-US', 'ja-JP', 'ko-KR', 'vi-VN', 'fa-IR', 'ru-RU'];
    private const PROBLEM = 'translation_problem';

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
        // Without a queue, saving an article would wait for the service. The scheduled command does it then.
        if (TranslationEngine::fromSettings() && config('queue.default') !== 'sync') {
            TranslateJob::dispatch();
        }
    }

    /** Why the last attempt failed. The scheduler tries again when this is over. */
    public function problem(): ?string
    {
        $problem = Cache::get(self::PROBLEM);

        return $problem ? TranslationFailed::text(...$problem) : null;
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
            } catch (Throwable $e) {
                $known = $e instanceof TranslationFailed;
                // Trying the same again at once could cost money each time.
                Cache::put(self::PROBLEM, $known ? [$e->getMessage(), $e->values, $e->detail]
                    : ['Translation stopped because of an error. The log says more.'], now()->addMinutes(30));
                if (!$known) {
                    report($e);
                }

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
                if ($chunk && $length > 3000) {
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
     *
     * @param list<TranslationSource> $sources
     * @return Collection<string, Translation> by the key of the source
     */
    public function find(array $sources, string $language): Collection
    {
        $rows = Translation::query()->where('language', $language)->whereNotNull('fields')
            ->whereIn('item', array_column($sources, 'item'))
            ->get(['type', 'item', 'language', 'fields', 'source_hash', 'edited'])
            ->keyBy(fn (Translation $row) => implode("\n", [$row->type, $row->item, $row->language]));

        return collect($sources)->mapWithKeys(fn (TranslationSource $source) => [$source->key($language) => $source])
            ->map(fn (TranslationSource $source, string $key) => $rows->has($key) && $this->isShown($source, $rows[$key]) ? $rows[$key] : null)
            ->filter();
    }

    /** Whether members get this translation or still the original. */
    public function isShown(TranslationSource $source, Translation $row): bool
    {
        if ($row->fields === null || $row->language === $source->language) {
            return false;
        }
        if ($row->source_hash === $source->hash()) {
            return true;
        }
        // Outdated terms would make a promise that no longer holds. An outdated article can show
        // what the original now only shows to members with a subscription.
        if ($source->type === 'page' || self::access($source->fields['body'] ?? '') || self::access($row->fields['body'] ?? '')) {
            return false;
        }

        // Otherwise the last version stays while a new one is on its way, or until its editor renews it.
        return $row->edited || (TranslationEngine::fromSettings() && in_array($row->language, $this->languages(), true));
    }

    public static function sameAccess(string $original, string $translation): bool
    {
        return self::access($original) === self::access($translation);
    }

    /** @return list<string> the markers around what only members with a subscription see */
    private static function access(string $text): array
    {
        preg_match_all('/<!--access (?:start|end)-->/', $text, $found);

        return $found[0];
    }
}
