<?php

namespace App\Support;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;

/** The Markdown of articles and pages. Like the member theme, it leaves HTML as it is. */
final class Markdown
{
    public static function html(string $text): string
    {
        $environment = new Environment(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new StrikethroughExtension());

        return (string) (new MarkdownConverter($environment))->convert($text);
    }
}
