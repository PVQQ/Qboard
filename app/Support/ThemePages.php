<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/** Replaces pages of the compiled member theme with the ones in resources/theme. */
final class ThemePages
{
    // resources/theme/pages.js uses names from this build of theme/Xboard/assets/umi.js.
    private const BUNDLE = '69ff1e68dd44b84f803e631367b6fc9dfd52e79d049067fa52cfa859031f20dc';

    private const PAGES = ['SK' => 'BoardGuides', 'MX' => 'BoardPlans', 'rY' => 'BoardCheckout'];

    public static function supports(string $bundle): bool
    {
        return hash('sha256', $bundle) === self::BUNDLE;
    }

    /** @return array<string, string> replacements that each match once */
    public static function patches(): array
    {
        $patches = [];
        foreach (self::PAGES as $old => $new) {
            $patches["Promise.resolve().then((()=>$old))"] = "Promise.resolve().then((()=>$new))";
        }
        // With the trailing space no translation matches.
        $patches['e.$t("余额支付 ")'] = 'e.$t("余额支付")+"："';

        // The bundle is one function. Its names are only visible before its last bracket.
        $end = '}},function(){return t||(0,e[i(e)[0]])';

        return $patches + [$end => ";\n" . self::source() . "\n" . $end];
    }

    /** The menu icons. Without this, every visit loads them from public servers. */
    public static function icons(): string
    {
        return 'window.IconifyPreload=[' . File::get(resource_path('theme/icons.json')) . "];\n";
    }

    private static function source(): string
    {
        $json = static fn ($value) => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return 'const boardMessages=' . $json(File::json(resource_path('theme/messages.json'))) . ";\n"
            . 'const boardStyles=' . $json(File::get(resource_path('theme/pages.css'))) . ";\n"
            . File::get(resource_path('theme/pages.js'));
    }
}
