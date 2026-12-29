<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector;

class HtmlSanitizer
{
    /** @var array<int, string> */
    private const ALLOWED_TAGS = [
        'article', 'section', 'header', 'footer',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'p', 'br', 'hr', 'blockquote', 'pre', 'code',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'a', 'strong', 'b', 'em', 'i', 'u', 's', 'mark', 'small', 'sub', 'sup',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
        'figure', 'figcaption', 'img', 'div', 'span',
    ];

    /** @var array<int, string> */
    private const STRIP_BLOCKS = [
        'script', 'style', 'iframe', 'object', 'embed', 'applet', 'form', 'svg', 'math', 'template',
    ];

    /** @var array<int, string> */
    private const ALLOWED_ATTRS = [
        'href', 'target', 'rel', 'src', 'alt', 'title', 'width', 'height', 'loading', 'class', 'id', 'colspan', 'rowspan',
    ];

    public static function sanitizeHtml(string $rawHtml): string
    {
        if ($rawHtml === '') {
            return '';
        }
        $html = $rawHtml;
        foreach (self::STRIP_BLOCKS as $tag) {
            $html = (string) preg_replace("#<{$tag}\\b[^>]*>.*?</{$tag}\\s*>#is", '', $html);
            $html = (string) preg_replace("#<{$tag}\\b[^>]*/?>#is", '', $html);
        }
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);

        return (string) preg_replace_callback(
            '/<(\/?)([a-zA-Z0-9-]+)([^>]*)>/',
            static function (array $m): string {
                $closing = $m[1];
                $tag = strtolower($m[2]);
                $rawAttrs = $m[3];
                if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                    return '';
                }
                if ($closing === '/') {
                    return "</{$tag}>";
                }
                $attrs = [];
                $hasBlank = false;
                $hasRel = false;
                if (preg_match_all('/([a-zA-Z_:.-]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $rawAttrs, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $attrMatch) {
                        $name = strtolower($attrMatch[1]);
                        if (!in_array($name, self::ALLOWED_ATTRS, true) || str_starts_with($name, 'on')) {
                            continue;
                        }
                        $val = $attrMatch[2] !== '' ? $attrMatch[2] : ($attrMatch[3] ?? ($attrMatch[4] ?? ''));
                        if (($name === 'href' || $name === 'src') && !self::isSafeUri($val, $name)) {
                            if ($name === 'href') {
                                $attrs[] = 'href="#"';
                            }
                            continue;
                        }
                        if ($name === 'target' && trim($val) === '_blank') {
                            $hasBlank = true;
                        }
                        if ($name === 'rel') {
                            $hasRel = true;
                        }
                        $attrs[] = $name . '="' . htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                    }
                }
                if ($tag === 'a' && $hasBlank && !$hasRel) {
                    $attrs[] = 'rel="noopener noreferrer"';
                }
                $selfClosing = str_ends_with(trim($rawAttrs), '/') || in_array($tag, ['br', 'hr', 'img'], true);
                $attrStr = $attrs ? ' ' . implode(' ', $attrs) : '';
                return '<' . $tag . $attrStr . ($selfClosing ? ' /' : '') . '>';
            },
            $html
        );
    }

    public static function sanitizeSlug(string $raw): string
    {
        $s = strtolower(trim($raw));
        $s = (string) preg_replace('/[^a-z0-9-]+/', '-', $s);
        $s = trim($s, '-');
        return $s !== '' ? substr($s, 0, 140) : 'article-' . time();
    }

    private static function isSafeUri(string $val, string $attr): bool
    {
        $decoded = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $collapsed = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $decoded));
        if (preg_match('/^(javascript|vbscript|data):/i', $collapsed)) {
            return false;
        }
        return str_starts_with($collapsed, 'https://')
            || str_starts_with($collapsed, 'http://')
            || str_starts_with($collapsed, '/')
            || str_starts_with($collapsed, './')
            || str_starts_with($collapsed, '#')
            || ($attr === 'href' && str_starts_with($collapsed, 'mailto:'));
    }
}
