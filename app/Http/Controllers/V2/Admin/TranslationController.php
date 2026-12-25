<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Knowledge;
use App\Models\Page;
use App\Models\Translation;
use App\Services\Translation\TranslationEngine;
use App\Services\Translation\TranslationFailed;
use App\Services\Translation\TranslationService;
use App\Services\Translation\TranslationSource;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TranslationController extends Controller
{
    public function __construct(private readonly TranslationService $translations)
    {
    }

    public function settings()
    {
        return $this->success([
            'provider' => admin_setting('translation_provider'),
            'has_key' => (string) admin_setting('translation_key') !== '',
            'endpoint' => admin_setting('translation_endpoint'),
            'model' => admin_setting('translation_model'),
            'languages' => $this->translations->languages(),
            'every_language' => TranslationService::LANGUAGES,
            'problem' => $this->translations->problem(),
            'waiting' => admin_setting('translation_provider') ? count($this->translations->pending()) : 0,
            // Articles that are written once for each language.
            'separate' => Knowledge::query()->where('show', true)->where('translate', false)
                ->selectRaw('language, count(*) as articles')->groupBy('language')->pluck('articles', 'language'),
        ]);
    }

    /** Shows the articles of one language to everyone and hides their copies in other languages. */
    public function merge(Request $request)
    {
        $language = $request->validate(['language' => ['required', Rule::in(TranslationService::LANGUAGES)]])['language'];
        Knowledge::query()->where('translate', false)->where('language', '!=', $language)->toBase()->update(['show' => false]);
        Knowledge::query()->where('language', $language)->toBase()->update(['translate' => true]);
        $this->translations->start();

        return $this->success(true);
    }

    public function saveSettings(Request $request)
    {
        $request->merge(['endpoint' => rtrim((string) $request->input('endpoint'), '/') ?: null]);
        $data = $request->validate([
            'provider' => ['nullable', Rule::in(TranslationEngine::PROVIDERS)],
            'key' => 'nullable|string|max:500',
            'endpoint' => 'nullable|url:http,https|max:500',
            'model' => 'nullable|required_if:provider,openai|string|max:200',
            'languages' => 'required_with:provider|array',
            'languages.*' => Rule::in(TranslationService::LANGUAGES),
        ], [
            'endpoint.*' => __('Enter the API address with http:// or https://.'),
            'model.*' => __('Enter the name of the model.'),
            'languages.*' => __('Choose at least one language.'),
        ]);
        $provider = $data['provider'] ?? null;
        if (!$provider) {
            admin_setting(['translation_provider' => null, 'translation_key' => null]);

            return $this->success(true);
        }

        $saved = admin_setting('translation_provider') === $provider ? (string) admin_setting('translation_key') : '';
        $moved = (string) admin_setting('translation_endpoint') !== (string) ($data['endpoint'] ?? '');
        $key = $data['key'] ?? $saved;
        // The page never gets the key. A new address must not get the old one either.
        if (empty($data['key']) && $saved !== '' && $moved) {
            throw new ApiException(__('Enter the key for the new address. If it needs none, enter any text.'), 422);
        }
        // Only a model on a server of one's own can do without a key.
        if ($key === '' && !($provider === 'openai' && !empty($data['endpoint']))) {
            throw new ApiException(__('Enter the key of the translation service.'), 422);
        }
        try {
            $answer = (new TranslationEngine($provider, $key, $data['endpoint'] ?? '', $data['model'] ?? ''))
                ->translate(['Hello, <b id="1">world</b>!'], 'en-US', 'ja-JP');
        } catch (TranslationFailed $e) {
            throw new ApiException(TranslationFailed::text($e->getMessage(), $e->values, $e->detail), 422);
        }
        if (!$answer) {
            throw new ApiException(__('The translation service gave an answer that cannot be used. Try another model.'), 422);
        }

        admin_setting([
            'translation_provider' => $provider,
            'translation_key' => $key,
            'translation_endpoint' => $data['endpoint'] ?? null,
            'translation_model' => $data['model'] ?? null,
            'translation_languages' => implode(',', $data['languages']),
        ]);
        $this->translations->forgetProblem();
        $this->translations->start();

        return $this->success(true);
    }

    /** The translations of an article or page, one for each language. */
    public function fetch(Request $request)
    {
        $source = $this->source($request);
        $rows = Translation::query()->where('type', $source->type)->where('item', $source->item)->get()->keyBy('language');
        $languages = array_unique([...admin_setting('translation_provider') ? $this->translations->languages() : [], ...$rows->keys()]);

        return $this->success(array_values(array_map(function (string $language) use ($rows, $source) {
            $row = $rows->get($language);

            return [
                'language' => $language,
                'title' => $row?->fields['title'] ?? null,
                'body' => $row?->fields['body'] ?? null,
                'edited' => (bool) $row?->edited,
                'current' => $row?->source_hash === $source->hash(),
                'failed' => $row?->failed ?? 0,
                'shown' => $row && $this->translations->isShown($source, $row),
            ];
        }, array_filter($languages, static fn (string $language) => $language !== $source->language))));
    }

    /** Saves a translation that was corrected by hand. It then stays until someone asks for a new one. */
    public function save(Request $request)
    {
        $source = $this->source($request);
        $data = $request->validate([
            'language' => ['required', Rule::in(TranslationService::LANGUAGES)],
            'title' => 'required|string|max:250',
            'body' => [Rule::requiredIf(isset($source->fields['body'])), 'string'],
        ]);
        if (!TranslationService::sameAccess($source->fields['body'] ?? '', $data['body'] ?? '')) {
            throw new ApiException(__('The translation needs the same parts for members with a subscription as the original.'), 422);
        }
        Translation::updateOrCreate(['type' => $source->type, 'item' => $source->item, 'language' => $data['language']], [
            'fields' => array_intersect_key($data, $source->fields),
            'segments' => null,
            'source_hash' => $source->hash(),
            'edited' => true,
            'failed' => 0,
        ]);

        return $this->success(true);
    }

    /** Starts a new translation. The last one stays until the new one is there. */
    public function renew(Request $request)
    {
        $source = $this->source($request);
        $request->validate(['language' => ['required', Rule::in(TranslationService::LANGUAGES)]]);
        Translation::query()->where('type', $source->type)->where('item', $source->item)
            ->where('language', $request->input('language'))
            ->update(['edited' => false, 'segments' => null, 'source_hash' => null, 'failed' => 0]);
        $this->translations->forgetProblem();
        $this->translations->start();

        return $this->success(true);
    }

    /** The item is the id of an article, also for its category, or the name of a page. */
    private function source(Request $request): TranslationSource
    {
        $request->validate(['type' => ['required', Rule::in(['article', 'category', 'page'])], 'item' => 'required']);
        $item = $request->input('item');
        $source = match ($request->input('type')) {
            'article', 'category' => Knowledge::find($item),
            'page' => Page::where('slug', $item)->first(),
        };
        if (!$source) {
            throw new ApiException(__('Article does not exist'), 404);
        }

        return TranslationSource::{$request->input('type')}($source);
    }
}
