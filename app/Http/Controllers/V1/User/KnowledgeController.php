<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\KnowledgeResource;
use App\Models\Knowledge;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\Translation\TranslationService;
use App\Services\Translation\TranslationSource;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class KnowledgeController extends Controller
{
    private UserService $userService;
    private TranslationService $translations;

    public function __construct(UserService $userService, TranslationService $translations)
    {
        $this->userService = $userService;
        $this->translations = $translations;
    }

    public function fetch(Request $request)
    {
        $request->validate([
            'id' => 'nullable|sometimes|integer|min:1',
            'language' => 'nullable|sometimes|string|max:10',
            'keyword' => 'nullable|sometimes|string|max:255',
            'original' => 'nullable|sometimes|boolean',
        ]);

        return $request->input('id')
            ? $this->fetchSingle($request)
            : $this->fetchList($request);
    }

    private function fetchSingle(Request $request)
    {
        $knowledge = $this->buildKnowledgeQuery()
            ->where('id', $request->input('id'))
            ->first();

        if (!$knowledge) {
            return $this->fail([500, __('Article does not exist')]);
        }

        $knowledge = $this->inLanguage(collect([$knowledge]), $request->boolean('original') ? '' : (string) $request->input('language'))->first();
        $knowledge = $this->processKnowledgeContent($knowledge, $request->user());

        return $this->success(KnowledgeResource::make($knowledge));
    }

    private function fetchList(Request $request)
    {
        $language = (string) $request->input('language');
        $builder = $this->buildKnowledgeQuery(['id', 'category', 'title', 'updated_at', 'body', 'language', 'translate'])
            ->where(fn ($query) => $query->where('translate', true)->orWhere('language', $this->availableLanguage($language)))
            ->orderBy('sort', 'ASC');

        $keyword = $request->input('keyword');
        if ($keyword) {
            $builder = $builder->where(function ($query) use ($keyword) {
                $query->where('title', 'LIKE', "%{$keyword}%")
                    ->orWhere('body', 'LIKE', "%{$keyword}%");
            });
        }

        $knowledges = $this->inLanguage($builder->get(), $language)
            ->map(function ($knowledge) use ($request) {
                $knowledge = $this->processKnowledgeContent($knowledge, $request->user());
                return KnowledgeResource::make($knowledge);
            })
            ->groupBy('category');

        return $this->success($knowledges);
    }

    /** Puts in the translations of the articles that are for every language. */
    private function inLanguage(Collection $articles, string $language): Collection
    {
        $shared = $articles->where('translate', true);
        $found = $this->translations->find([
            ...$shared->map(TranslationSource::article(...)),
            ...$shared->uniqueStrict('category')->map(TranslationSource::category(...)),
        ], $language);

        return $articles->map(function (Knowledge $article) use ($found, $language) {
            $text = $article->translate ? $found->get(TranslationSource::article($article)->key($language)) : null;
            $category = $article->translate ? $found->get(TranslationSource::category($article)->key($language)) : null;

            return [
                ...$article->toArray(),
                ...$text?->fields ?? [],
                'category' => $category?->fields['title'] ?? $article->category,
                // Members can open the original of a text that nobody has checked.
                'translated_from' => $text && !$text->edited ? $article->language : null,
            ];
        });
    }

    /** Some sites write one article for each language. Show those of another language rather than an empty page. */
    private function availableLanguage(string $wanted): string
    {
        $available = $this->buildKnowledgeQuery(['language'])->where('translate', false)->distinct()->pluck('language');
        $others = str_starts_with($wanted, 'zh') ? ['zh-CN', 'zh-TW', 'en-US'] : ['en-US', 'zh-CN'];

        return collect([$wanted, ...$others])->intersect($available)->first() ?? $available->first() ?? $wanted;
    }

    private function buildKnowledgeQuery(array $select = ['*'])
    {
        return Knowledge::select($select)->where('show', 1);
    }

    private function processKnowledgeContent(array $knowledge, User $user): array
    {
        if (!isset($knowledge['body'])) {
            return $knowledge;
        }

        if (!$this->userService->isAvailable($user)) {
            $this->formatAccessData($knowledge['body']);
        }
        $subscribeUrl = Helper::getSubscribeUrl($user['token']);
        $knowledge['body'] = $this->replacePlaceholders($knowledge['body'], $subscribeUrl);

        return $knowledge;
    }

    private function formatAccessData(&$body): void
    {
        $rules = [
            [
                'type' => 'regex',
                'pattern' => '/<!--access start-->(.*?)<!--access end-->/s',
                'replacement' => '<div class="v2board-no-access">' . __('You must have a valid subscription to view content in this area') . '</div>'
            ]
        ];

        $this->applyReplacementRules($body, $rules);
    }

    private function replacePlaceholders(string $body, string $subscribeUrl): string
    {
        $rules = [
            [
                'type' => 'string',
                'search' => '{{siteName}}',
                'replacement' => admin_setting('app_name', 'Qboard')
            ],
            [
                'type' => 'string',
                'search' => '{{subscribeUrl}}',
                'replacement' => $subscribeUrl
            ],
            [
                'type' => 'string',
                'search' => '{{urlEncodeSubscribeUrl}}',
                'replacement' => urlencode($subscribeUrl)
            ],
            [
                'type' => 'string',
                'search' => '{{safeBase64SubscribeUrl}}',
                'replacement' => str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($subscribeUrl))
            ]
        ];

        $this->applyReplacementRules($body, $rules);
        return $body;
    }

    private function applyReplacementRules(string &$body, array $rules): void
    {
        foreach ($rules as $rule) {
            if ($rule['type'] === 'regex') {
                $body = preg_replace($rule['pattern'], $rule['replacement'], $body);
            } else {
                $body = str_replace($rule['search'], $rule['replacement'], $body);
            }
        }
    }
}
