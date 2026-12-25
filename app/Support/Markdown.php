<?php

namespace App\Support;

use League\CommonMark\Delimiter\DelimiterInterface;
use League\CommonMark\Delimiter\Processor\DelimiterProcessorInterface;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Strikethrough\StrikethroughDelimiterProcessor;
use League\CommonMark\Extension\Strikethrough\StrikethroughRenderer;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Inline\AbstractStringContainer;

/** The Markdown of articles and pages. Like the member theme, it leaves HTML as it is. */
final class Markdown
{
    public static function html(string $text): string
    {
        $environment = new Environment(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addDelimiterProcessor(self::strikethrough());
        $environment->addRenderer(Strikethrough::class, new StrikethroughRenderer());

        return (string) (new MarkdownConverter($environment))->convert($text);
    }

    /** Two tildes strike text through. One does not, as in "5~10 GB". */
    private static function strikethrough(): DelimiterProcessorInterface
    {
        return new class (new StrikethroughDelimiterProcessor()) implements DelimiterProcessorInterface {
            public function __construct(private readonly DelimiterProcessorInterface $usual)
            {
            }

            public function getOpeningCharacter(): string
            {
                return '~';
            }

            public function getClosingCharacter(): string
            {
                return '~';
            }

            public function getMinLength(): int
            {
                return 2;
            }

            public function getDelimiterUse(DelimiterInterface $opener, DelimiterInterface $closer): int
            {
                return $opener->getLength() === 2 && $closer->getLength() === 2 ? 2 : 0;
            }

            public function process(AbstractStringContainer $opener, AbstractStringContainer $closer, int $delimiterUse): void
            {
                $this->usual->process($opener, $closer, $delimiterUse);
            }
        };
    }
}
