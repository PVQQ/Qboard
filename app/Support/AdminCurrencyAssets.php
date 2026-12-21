<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class AdminCurrencyAssets
{
    private const OUTPUT = 'assets/admin-display';
    private const PRELUDE = 'js/admin-currency.js';

    // The upstream submodule ships a compiled entry, without the React sources.
    // Match only monetary literals. The editor also contains non-monetary yen signs.
    private const REPLACEMENTS = [
        '"¥"' => [13, 'xboardMoney.symbol'],
        '" ¥"' => [2, '(" "+xboardMoney.symbol)'],
        '"¥0.00"' => [4, '(xboardMoney.symbol+"0.00")'],
        '`¥${' => [6, '`${xboardMoney.symbol}${'],
        'children:"CNY"' => [1, 'children:xboardMoney.code'],
        'unit:"元"' => [1, 'unit:xboardMoney.symbol'],
        '"common:currency.yuan","元"' => [1, '"common:currency.yuan",xboardMoney.code'],
        'saveSettings:e=>RL(CT+"/config/save",e)' => [
            1, 'saveSettings:e=>RL(CT+"/config/save",e).then(result=>xboardMoney.saved(e,result))',
        ],
    ];

    public static function script(string $entry): string
    {
        $output = self::output($entry);
        return is_file(public_path($output)) ? $output : 'assets/admin/' . $entry;
    }

    private static function extensions(): array
    {
        return array_merge(glob(resource_path('admin/*.php')) ?: [], glob(resource_path('admin/*.js')) ?: []);
    }

    private static function output(string $entry): string
    {
        $version = substr(hash('sha256', hash_file('sha256', __FILE__)
            . hash_file('sha256', resource_path(self::PRELUDE))
            . implode('', array_map(fn ($file) => hash_file('sha256', $file), self::extensions()))), 0, 12);
        return self::OUTPUT . '/' . $version . '-' . basename($entry);
    }

    public static function publish(): void
    {
        $source = public_path('assets/admin');
        $entry = File::json($source . '/manifest.json')['index.html']['file'] ?? '';
        if (!preg_match('~^assets/index-[\\w-]+\\.js$~D', $entry)) {
            throw new RuntimeException('Unsupported admin entry. Check public/assets/admin.');
        }
        $output = public_path(self::output($entry));
        $bundle = File::get($source . '/' . $entry);
        // Locate edits on the original bundle. strtr with a component-sized key
        // examines up to that many bytes at each position in the 6 MiB entry.
        $edits = [];
        $locate = static function ($literal, $replacement, $expected) use ($bundle, &$edits) {
            $offset = $count = 0;
            $length = strlen($literal);
            while (($at = strpos($bundle, $literal, $offset)) !== false) {
                if (isset($edits[$at]) || ++$count > $expected) {
                    throw new RuntimeException('Ambiguous admin integration: ' . substr($literal, 0, 48));
                }
                $edits[$at] = [$length, $replacement];
                $offset = $at + $length;
            }
            if ($count !== $expected) {
                throw new RuntimeException('Review admin integration: ' . substr($literal, 0, 48));
            }
        };
        foreach (self::REPLACEMENTS as $literal => [$expected, $replacement]) {
            $locate($literal, $replacement, $expected);
        }

        $prelude = File::get(resource_path(self::PRELUDE));
        foreach (self::extensions() as $file) {
            if (str_ends_with($file, '.js')) {
                $prelude .= "\n" . File::get($file);
                continue;
            }
            foreach (require $file as $original => $replacement) {
                $locate($original, $replacement, 1);
            }
        }

        ksort($edits);
        $offset = 0;
        $result = $prelude . "\n";
        foreach ($edits as $at => [$length, $replacement]) {
            if ($at < $offset) {
                throw new RuntimeException('Overlapping admin component edits.');
            }
            $result .= substr($bundle, $offset, $at - $offset) . $replacement;
            $offset = $at + $length;
        }
        $result .= substr($bundle, $offset);
        File::ensureDirectoryExists(dirname($output));
        // Monaco resolves its workers against import.meta.url.
        foreach (glob($source . '/assets/*.worker-*.js') as $worker) {
            $dest = dirname($output) . '/' . basename($worker);
            if (!is_file($dest)) {
                File::replace($dest, File::get($worker), 0644);
            }
        }
        File::replace($output, $result, 0644);
    }
}
