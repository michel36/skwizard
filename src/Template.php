<?php

declare(strict_types=1);

namespace SkWizard;

/**
 * Placeholders: {{name}} or {{name|fallback}}.
 */
final class Template
{
    public function __construct(
        public readonly string $subject,
        public readonly string $html,
        public readonly ?string $text,
    ) {
    }

    public static function fromDir(string $dir): self
    {
        $read = static function (string $file, bool $required) use ($dir): ?string {
            $path = rtrim($dir, '/') . '/' . $file;
            if (!is_file($path)) {
                if ($required) {
                    throw new \RuntimeException("Template file missing: {$path}");
                }
                return null;
            }
            return (string) file_get_contents($path);
        };

        return new self(
            trim((string) $read('subject.txt', true)),
            (string) $read('body.html', true),
            $read('body.txt', false),
        );
    }

    public static function render(string $tpl, array $vars, bool $escapeHtml = false): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([A-Za-z0-9_]+)\s*(?:\|([^}]*))?\}\}/',
            static function (array $m) use ($vars, $escapeHtml): string {
                $value = (string) ($vars[$m[1]] ?? '');
                if (trim($value) === '' && isset($m[2])) {
                    $value = trim($m[2]);
                }
                return $escapeHtml ? htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value;
            },
            $tpl
        );
    }

    public static function htmlToText(string $html): string
    {
        $text = preg_replace('#<(head|style|script)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $text = preg_replace_callback(
            '#<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is',
            static function (array $m): string {
                $label = trim(strip_tags($m[2]));
                return $label === '' || $label === $m[1] ? $m[1] : "{$label} ({$m[1]})";
            },
            $text
        ) ?? $text;
        $text = preg_replace('#<br\s*/?>#i', "\n", $text) ?? $text;
        $text = preg_replace('#</(p|div|h[1-6]|tr|li|table)>#i', "\n\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        $text = preg_replace("/ *\n */", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text) . "\n";
    }
}
