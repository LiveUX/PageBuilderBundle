<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

/**
 * Page-level settings (SEO & social sharing). Stored per draft / published / scheduled snapshot.
 * Only known keys survive normalization, with length caps and type coercion.
 */
final class PageMeta
{
    public const int MAX_TITLE = 160;
    public const int MAX_DESCRIPTION = 320;
    public const int MAX_IMAGE = 500;

    /**
     * @return array{title?: string, description?: string, ogImage?: string, noindex?: bool}
     */
    public static function normalize(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $meta = [];
        $title = self::cleanText($raw['title'] ?? null, self::MAX_TITLE);
        if ($title !== '') {
            $meta['title'] = $title;
        }
        $description = self::cleanText($raw['description'] ?? null, self::MAX_DESCRIPTION);
        if ($description !== '') {
            $meta['description'] = $description;
        }
        $image = self::cleanImage($raw['ogImage'] ?? null);
        if ($image !== '') {
            $meta['ogImage'] = $image;
        }
        if (in_array($raw['noindex'] ?? false, [true, 1, '1', 'true'], true)) {
            $meta['noindex'] = true;
        }

        return $meta;
    }

    private static function cleanImage(mixed $value): string
    {
        $clean = self::cleanText($value, self::MAX_IMAGE);
        if ($clean === '' || str_contains($clean, '\\') || str_contains($clean, '..') || str_starts_with($clean, '//')) {
            return '';
        }

        if (str_starts_with($clean, '/')) {
            return $clean;
        }

        $scheme = parse_url($clean, PHP_URL_SCHEME);
        if (is_string($scheme) && $scheme !== '') {
            $host = parse_url($clean, PHP_URL_HOST);

            return (preg_match('~^https?://~i', $clean) === 1 && is_string($host) && $host !== '')
                ? $clean
                : '';
        }

        return preg_match('/^[a-zA-Z0-9._\/-]+$/', $clean) === 1 ? $clean : '';
    }

    private static function cleanText(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            return '';
        }
        // Collapse control characters / newlines so values are safe inside <meta content="…">
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';

        return mb_substr(trim($clean), 0, $max);
    }
}
