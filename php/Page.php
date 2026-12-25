<?php

declare(strict_types=1);

namespace Market;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use Throwable;

/**
 * What an author wrote about a project, as a tree of the few parts we know: a text, or {t: part, a: {href, src, alt, start}, c: children}.
 * The browser builds it from its own elements, so nothing of the author's HTML ever gets there.
 */
final class Page
{
    private const array KNOWN = ['p', 'br', 'hr', 'strong', 'em', 'u', 's', 'code', 'pre', 'blockquote', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'img', 'details', 'summary', 'sub', 'sup', 'kbd', 'h3', 'h4', 'h5', 'h6', 'div'];

    private const array SAME = ['b' => 'strong', 'i' => 'em', 'del' => 's', 'strike' => 's', 'ins' => 'u', 'center' => 'div', 'section' => 'div', 'article' => 'div', 'h1' => 'h3', 'h2' => 'h3', 'h3' => 'h4', 'h4' => 'h5', 'h5' => 'h6', 'tt' => 'code'];

    private const array GONE = ['script', 'style', 'template', 'object', 'embed', 'form', 'input', 'button', 'select', 'textarea', 'svg', 'math', 'head', 'title', 'noscript', 'audio', 'video', 'canvas', 'link', 'meta', 'base'];

    private int $left = 6000;

    /** @param array{kind: string, text: string} $written @return list<mixed> */
    public static function tree(array $written): array
    {
        $text = mb_scrub(mb_strcut($written['text'], 0, 200000));
        if (trim($text) === '') {
            return [];
        }
        // Thousands of brackets cost the reader of Markdown more memory than the panel has. No honest page comes near this.
        if ($written['kind'] !== 'html' && (substr_count($text, '[') > 4000 || preg_match_all('/[*_`<!\n]/', $text) > 25000)) {
            return [['t' => 'pre', 'c' => [mb_strcut($text, 0, 60000)]]];
        }
        try {
            $html = $written['kind'] === 'html' ? $text : self::markdown($text);
            $page = new DOMDocument;
            $before = libxml_use_internal_errors(true);
            $page->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        } catch (Throwable) {
            return [$text];
        }
        $body = $page->getElementsByTagName('body')->item(0);

        return $body === null ? [] : (new self)->children($body, 0);
    }

    private static function markdown(string $text): string
    {
        $all = new Environment(['html_input' => 'allow', 'max_nesting_level' => 40, 'max_delimiters_per_line' => 500]);
        // Not the whole GitHub set: that one writes forbidden parts out as text, here they simply go in element().
        foreach ([new CommonMarkCoreExtension, new AutolinkExtension, new StrikethroughExtension, new TableExtension] as $one) {
            $all->addExtension($one);
        }

        return (string) (new MarkdownConverter($all))->convert($text);
    }

    /** @return list<mixed> */
    private function children(DOMNode $node, int $depth): array
    {
        $found = [];
        foreach ($depth > 40 ? [] : $node->childNodes as $child) {
            if (--$this->left < 0) {
                break;
            }
            if ($child instanceof DOMText) {
                $text = $child->data;
                if (trim($text) !== '' || $text === ' ' || $node->nodeName === 'pre' || $node->nodeName === 'code') {
                    $found[] = $text;
                } elseif ($found !== []) {
                    $found[] = ' ';
                }
            } elseif ($child instanceof DOMElement) {
                array_push($found, ...$this->element($child, $depth));
            }
        }

        return $found;
    }

    /** @return list<mixed> */
    private function element(DOMElement $one, int $depth): array
    {
        $name = strtolower($one->nodeName);
        if (in_array($name, self::GONE, true)) {
            return [];
        }
        if ($name === 'iframe') {
            $link = self::open($one->getAttribute('src'));

            return $link === null ? [] : [['t' => 'p', 'c' => [['t' => 'a', 'a' => ['href' => $link], 'c' => [(string) parse_url($link, PHP_URL_HOST)]]]]];
        }
        $name = self::SAME[$name] ?? $name;
        if ($name === 'img') {
            $src = self::link($one->getAttribute('src'));
            if ($src !== null && preg_match('#(shields\.io|badgen\.net|badge)\S*discord|discord[^/]*badge|discord(app)?\.com/(api|widget|invite)#i', $src)) {
                return [];
            }

            return $src === null ? [] : [['t' => 'img', 'a' => ['src' => self::picture($src, 'wide'), 'alt' => mb_substr($one->getAttribute('alt'), 0, 200)]]];
        }
        $inside = $this->children($one, $depth + 1);
        if (! in_array($name, self::KNOWN, true)) {
            return $inside;
        }
        $part = ['t' => $name];
        if ($name === 'a') {
            $link = self::open($one->getAttribute('href'));
            if ($link === null) {
                // A button to Discord goes as a whole: its picture is not left standing. Words around it stay, as words.
                return self::link($one->getAttribute('href')) === null ? $inside : array_values(array_filter($inside, fn (mixed $part): bool => is_string($part) || $part['t'] !== 'img'));
            }
            $part['a'] = ['href' => $link];
        }
        if ($name === 'ol' && (int) $one->getAttribute('start') > 1) {
            $part['a'] = ['start' => (int) $one->getAttribute('start')];
        }
        if (in_array($name, ['br', 'hr'], true)) {
            return [$part];
        }

        return $inside === [] && ! in_array($name, ['td', 'th'], true) ? [] : [$part + ['c' => $inside]];
    }

    /** An address a person would be sent to. Invitations to Discord are not offered: Zrzur is the only messenger we name. */
    public static function open(?string $address): ?string
    {
        $link = self::link($address);

        return $link === null || preg_match('#(^|\.)(discord(app)?\.(com|gg|me|io|new|gift)|dsc\.gg|discordsrv\.vip)$#i', rtrim((string) parse_url($link, PHP_URL_HOST), '.')) ? null : $link;
    }

    public static function link(?string $address): ?string
    {
        $address = trim((string) $address);
        if (str_starts_with($address, '//')) {
            $address = "https:$address";
        }

        return strlen($address) < 1500 && preg_match('#^https?://[\p{L}\p{N}.-]+(:\d+)?([/?\#][^\s"<>\\\\]*)?$#iu', $address) ? $address : null;
    }

    /** Pictures come through the panel. The signature makes sure that it only fetches addresses it has given out itself. What was made small before has its file. */
    public static function picture(?string $address, string $size = 'small'): ?string
    {
        $address = self::link($address === null ? null : (string) preg_replace('/^http:/i', 'https:', $address));

        return $address === null ? null : Thumbs::ready($address, $size) ?? '/extensions/market/picture?'.http_build_query(['of' => $address, 'by' => self::sign($address)]);
    }

    public static function sign(string $address): string
    {
        return substr(hash_hmac('sha256', "market-picture:$address", (string) config('app.key')), 0, 32);
    }
}
