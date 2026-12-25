<?php

namespace App\Services\Translation;

use App\Support\Markdown;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Splits a text into the parts that a translation service gets, and puts the translated parts back.
 * The service only sees numbered tags. Links, code, pictures, comments and {{variables}} never depend on its answer.
 */
final class TranslatableDocument
{
    /** Elements within a sentence. Every other element starts a new part. */
    private const INLINE = ['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'del', 'em', 'font', 'i', 'img', 'ins', 'kbd', 'label', 'mark',
        'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'u', 'var', 'wbr'];
    private const FIXED = ['br', 'code', 'iframe', 'img', 'kbd', 'math', 'pre', 'samp', 'script', 'style', 'svg', 'template', 'textarea', 'wbr'];

    private DOMDocument $dom;
    /** @var list<array{nodes: list<DOMNode>, text: string, elements: array<int, DOMNode>}> */
    private array $parts = [];

    /** @param array<string, string> $variables what stands for each variable in the HTML */
    private function __construct(string $html, private readonly array $variables, private readonly bool $plain)
    {
        $this->dom = self::parse($html);
        $this->split($this->body());
    }

    public static function markdown(string $markdown): self
    {
        return self::from($markdown, Markdown::html(...), false);
    }

    public static function plain(string $text): self
    {
        return self::from($text, htmlspecialchars(...), true);
    }

    private static function from(string $text, callable $toHtml, bool $plain): self
    {
        // As letters and digits, a variable also survives in an address and in an attribute.
        $prefix = 'qbvar';
        while (str_contains($text, $prefix)) {
            $prefix .= 'x';
        }
        $variables = [];
        $text = preg_replace_callback('/\{\{\w+\}\}/', function (array $match) use (&$variables, $prefix) {
            $name = array_search($match[0], $variables, true) ?: $prefix . count($variables) . 'z';
            $variables[$name] = $match[0];

            return $name;
        }, $text);

        return new self($toHtml($text), $variables, $plain);
    }

    /** @return list<string> the parts, as HTML with numbered tags */
    public function parts(): array
    {
        return array_column($this->parts, 'text');
    }

    /**
     * @param array<string, string> $translations by part
     * @return array{string, int} the translated text and the number of parts that stay as they were
     */
    public function translate(array $translations): array
    {
        $failed = 0;
        foreach ($this->parts as ['nodes' => $nodes, 'text' => $text, 'elements' => $elements]) {
            $translated = isset($translations[$text]) ? $this->restore($translations[$text], $elements) : null;
            if ($translated === null) {
                $failed++;
                continue;
            }
            foreach ($translated as $node) {
                $nodes[0]->parentNode->insertBefore($node, $nodes[0]);
            }
            foreach ($nodes as $node) {
                $node->parentNode->removeChild($node);
            }
        }

        return [$this->output(), $failed];
    }

    private function body(): DOMElement
    {
        return $this->dom->getElementsByTagName('body')->item(0);
    }

    private function output(): string
    {
        if ($this->plain) {
            return strtr($this->body()->textContent, $this->variables);
        }
        // Member pages read the text as Markdown. An empty line would end the HTML there.
        foreach (['script', 'style'] as $name) {
            foreach (iterator_to_array($this->dom->getElementsByTagName($name)) as $code) {
                $code->textContent = preg_replace('/\n\s*\n/', "\n", $code->textContent);
            }
        }
        $html = '';
        foreach ($this->body()->childNodes as $node) {
            $html .= $this->dom->saveHTML($node);
        }
        $html = preg_replace(['/\r\n?/', '/\n([ \t]*)\n/'], ["\n", "\n$1&#10;"], trim($html));

        return "<div>\n" . strtr($html, $this->variables) . "\n</div>";
    }

    private static function parse(string $html): DOMDocument
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $dom->encoding = 'utf-8';

        return $dom;
    }

    private function split(DOMNode $parent): void
    {
        $sentence = [];
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof DOMText || ($node instanceof DOMElement && self::isInline($node))) {
                $sentence[] = $node;
                continue;
            }
            $this->add($sentence);
            $sentence = [];
            if ($node instanceof DOMElement && !self::isFixed($node)) {
                $this->split($node);
            }
        }
        $this->add($sentence);
    }

    /** @param list<DOMNode> $nodes */
    private function add(array $nodes): void
    {
        $elements = [];
        $text = trim(implode('', array_map(function (DOMNode $node) use (&$elements) {
            return $this->describe($node, $elements);
        }, $nodes)));
        // Without a letter outside of the fixed parts there is nothing to translate.
        if (preg_match('/\p{L}/u', html_entity_decode(strip_tags(preg_replace('~<span id="\d+" translate="no">.*?</span>~s', '', $text))))) {
            $this->parts[] = compact('nodes', 'text', 'elements');
        }
    }

    /** @param array<int, DOMNode> $elements */
    private function describe(DOMNode $node, array &$elements): string
    {
        $number = static function (DOMNode $node) use (&$elements): int {
            $elements[count($elements) + 1] = $node;

            return count($elements);
        };
        if ($node instanceof DOMText) {
            $names = implode('|', array_keys($this->variables)) ?: '(?!)';

            return implode('', array_map(function (string $text) use ($number) {
                return isset($this->variables[$text])
                    ? '<span id="' . $number($this->dom->createTextNode($text)) . '" translate="no">' . $this->variables[$text] . '</span>'
                    : htmlspecialchars(preg_replace('/\s+/u', ' ', $text), ENT_NOQUOTES);
            }, preg_split('/(' . $names . ')/', $node->data, -1, PREG_SPLIT_DELIM_CAPTURE)));
        }
        if (!$node instanceof DOMElement) {
            return '';
        }
        $name = $node->tagName;
        $id = $number($node);
        if ($name === 'br') {
            return "<br id=\"$id\">";
        }
        if (self::isFixed($node)) {
            return "<span id=\"$id\" translate=\"no\">" . htmlspecialchars(strtr($node->textContent, $this->variables), ENT_NOQUOTES) . '</span>';
        }
        $content = '';
        foreach ($node->childNodes as $child) {
            $content .= $this->describe($child, $elements);
        }

        return "<$name id=\"$id\">$content</$name>";
    }

    /**
     * @param array<int, DOMNode> $elements
     * @return list<DOMNode>|null null when the answer lost a link, code, a picture or a variable
     */
    private function restore(string $answer, array $elements): ?array
    {
        $found = [];
        $build = function (DOMNode $node) use (&$build, &$found, $elements): array {
            if ($node instanceof DOMText) {
                return [$this->dom->createTextNode(preg_replace('/\s+/u', ' ', $node->data))];
            }
            if (!$node instanceof DOMElement) {
                return [];
            }
            $id = (int) $node->getAttribute('id');
            $original = $elements[$id] ?? null;
            if ($original && !($original instanceof DOMElement && !self::isFixed($original))) {
                $found[$id] = true;

                return [$original->cloneNode(true)];
            }
            $children = array_merge([], ...array_map($build, iterator_to_array($node->childNodes, false)));
            if (!$original) {
                return $children;
            }
            $found[$id] = true;
            $copy = $original->cloneNode(false);
            foreach ($children as $child) {
                $copy->appendChild($child);
            }

            return [$copy];
        };
        $nodes = array_merge([], ...array_map($build, iterator_to_array(
            self::parse($answer)->getElementsByTagName('body')->item(0)->childNodes,
            false,
        )));
        foreach ($elements as $id => $element) {
            $optional = $element instanceof DOMElement && !self::isFixed($element) && $element->tagName !== 'a';
            if (!isset($found[$id]) && !$optional) {
                return null;
            }
        }
        $text = implode('', array_map(static fn (DOMNode $node) => $node->textContent, $nodes));

        return trim($text) === '' ? null : $nodes;
    }

    private static function isInline(DOMElement $element): bool
    {
        if (!in_array($element->tagName, self::INLINE, true)) {
            return false;
        }
        foreach ($element->childNodes as $child) {
            if (!$child instanceof DOMText && !($child instanceof DOMElement && self::isInline($child))) {
                return false;
            }
        }

        return true;
    }

    private static function isFixed(DOMElement $element): bool
    {
        return in_array($element->tagName, self::FIXED, true)
            || $element->getAttribute('translate') === 'no'
            || preg_match('/(^|\s)notranslate(\s|$)/', $element->getAttribute('class'));
    }
}
