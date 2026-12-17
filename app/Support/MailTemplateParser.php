<?php

namespace App\Support;

class MailTemplateParser
{
    public const PLACEHOLDER_REGEX = '/\{\{\s*([a-zA-Z0-9_.-]+)(?:\s*\|\s*([^}]*?))?\s*\}\}/';

    /**
     * Extract structured placeholder tokens from template text.
     *
     * @return array<int, array{raw: string, key: string, default: ?string}>
     */
    public static function extract(string $text): array
    {
        if ($text === '') {
            return [];
        }

        preg_match_all(self::PLACEHOLDER_REGEX, $text, $matches, PREG_SET_ORDER);
        $tokens = [];
        foreach ($matches as $m) {
            $tokens[] = [
                'raw' => $m[0],
                'key' => $m[1],
                'default' => array_key_exists(2, $m) ? trim((string) $m[2]) : null,
            ];
        }
        return $tokens;
    }

    /**
     * Validate placeholders for syntax correctness, allowed keys, and required keys.
     *
     * @param array<int, string> $requiredVars
     * @param array<int, string> $allowedVars
     * @return array<int, string>
     */
    public static function validate(
        string $text,
        array $requiredVars = [],
        array $allowedVars = [],
        bool $requireAllRequired = true
    ): array {
        $errors = [];
        $tokens = self::extract($text);
        $presentKeys = [];

        foreach ($tokens as $token) {
            $presentKeys[$token['key']] = true;
            if (!empty($allowedVars) && !in_array($token['key'], $allowedVars, true)) {
                $errors[] = "未知或不允许的占位符: {{{$token['key']}}}";
            }
        }

        // Reject malformed {{ ... }} expressions that do not match the valid placeholder grammar.
        $stripped = (string) preg_replace(self::PLACEHOLDER_REGEX, '', $text);
        if (str_contains($stripped, '{{') || str_contains($stripped, '}}')) {
            $errors[] = '存在无效的占位符语法，请检查 {{...}} 格式';
        }

        if ($requireAllRequired) {
            foreach ($requiredVars as $var) {
                if (!isset($presentKeys[$var])) {
                    $errors[] = "缺少必要占位符: {{{$var}}}";
                }
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Render placeholders cleanly for both plain text (subject) and HTML body.
     */
    public static function render(
        string $template,
        array $vars = [],
        bool $escapeHtml = true,
        bool $rawContentAllowed = false
    ): string {
        if ($template === '') {
            return '';
        }

        return (string) preg_replace_callback(self::PLACEHOLDER_REGEX, function ($m) use ($vars, $escapeHtml, $rawContentAllowed) {
            $key = $m[1] ?? '';
            $default = array_key_exists(2, $m) ? trim((string) $m[2]) : null;

            $hasValue = array_key_exists($key, $vars) && $vars[$key] !== null && $vars[$key] !== '';
            if (!$hasValue) {
                if ($default !== null) {
                    return $escapeHtml ? e($default) : $default;
                }
                return $m[0];
            }

            $value = $vars[$key];
            if (is_bool($value)) {
                $str = $value ? '1' : '0';
            } elseif (is_scalar($value)) {
                $str = (string) $value;
            } else {
                $str = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            }

            if ($rawContentAllowed && $key === 'content') {
                return $str;
            }

            return $escapeHtml ? e($str) : $str;
        }, $template);
    }
}
