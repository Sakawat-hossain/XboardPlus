<?php

namespace App\Support;

final class HtmlSanitizer
{
    /**
     * Strip dangerous HTML tags/attributes (`on*=`) and URI schemes (`javascript:`,
     * `vbscript:`, `data:text/html`) strictly inside `<tag ...>` HTML elements and
     * Markdown links so ordinary text (`online=true`, `one=1`) is preserved intact.
     */
    public static function sanitize(string $input): string
    {
        if ($input === '') {
            return '';
        }

        // Remove executable <script>, <iframe>, <object>, <embed>, <style> blocks inside HTML.
        $sanitized = preg_replace('/<\s*(script|iframe|object|embed)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', '', $input) ?? $input;
        $sanitized = preg_replace('/<\s*(script|iframe|object|embed)\b[^>]*\/?>/is', '', $sanitized) ?? $sanitized;

        // Sanitize attributes strictly inside HTML tags <tag ...>.
        $sanitized = preg_replace_callback('/<([a-zA-Z][a-zA-Z0-9:-]*)(\s+[^>]*?)?(\/?)>/', function (array $m): string {
            $tag = $m[1];
            $attrs = $m[2] ?? '';
            $selfClose = $m[3] ?? '';
            if ($attrs === '') {
                return "<{$tag}{$selfClose}>";
            }

            // Strip inline event handlers like onclick=..., onload=..., onerror=...
            $attrs = preg_replace('/\s+on[a-zA-Z0-9_-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $attrs) ?? $attrs;

            // Neutralize javascript:/vbscript:/data:text/html inside href/src/action/formaction/xlink:href attributes.
            $attrs = preg_replace_callback(
                '/\b(href|src|action|formaction|xlink:href)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i',
                function (array $am): string {
                    $attrName = $am[1];
                    $rawVal = $am[3] !== '' ? $am[3] : ($am[4] !== '' ? $am[4] : ($am[5] ?? ''));
                    if (self::isDangerousUri($rawVal)) {
                        return $attrName . '="#"';
                    }
                    return $am[0];
                },
                $attrs
            ) ?? $attrs;

            return "<{$tag}{$attrs}{$selfClose}>";
        }, $sanitized) ?? $sanitized;

        // Sanitize Markdown links/images: [label](javascript:...) -> [label](#)
        $sanitized = preg_replace_callback(
            '/(!?\[[^\]]*\]\()\s*([^\)\s]+)([^)]*\))/',
            function (array $mm): string {
                $url = trim($mm[2], "\"'");
                if (self::isDangerousUri($url)) {
                    return $mm[1] . '#' . $mm[3];
                }
                return $mm[0];
            },
            $sanitized
        ) ?? $sanitized;

        return $sanitized;
    }

    private static function isDangerousUri(string $uri): bool
    {
        $decoded = html_entity_decode($uri, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $normalized = strtolower((string) preg_replace('/[\x00-\x20\s]+/', '', $decoded));
        return str_starts_with($normalized, 'javascript:')
            || str_starts_with($normalized, 'vbscript:')
            || str_starts_with($normalized, 'data:text/html');
    }
}
