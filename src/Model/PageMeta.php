<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

use LiveUX\PageBuilderBundle\Security\LinkValidator;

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
        if (!is_string($value) || preg_match('/[\x00-\x1F\x7F<>"\'`]/', $value) === 1) {
            return '';
        }

        $clean = trim($value);
        if (
            $clean === ''
            || mb_strlen($clean) > self::MAX_IMAGE
            || str_contains($clean, '\\')
            || str_contains($clean, '..')
            || str_starts_with($clean, '//')
        ) {
            return '';
        }

        $parts = parse_url($clean);
        if (!is_array($parts)) {
            return '';
        }

        $scheme = $parts['scheme'] ?? null;
        if (is_string($scheme) && $scheme !== '') {
            if (preg_match('/\s/', $clean) === 1 || isset($parts['user']) || isset($parts['pass'])) {
                return '';
            }
            $host = $parts['host'] ?? null;

            return (preg_match('~^https?://~i', $clean) === 1 && is_string($host) && LinkValidator::isValidHttpHost($host))
                ? $clean
                : '';
        }

        return str_contains($clean, ':') ? '' : $clean;
    }

    private static function cleanText(mixed $value, int $max): string
    {
        if (!is_string($value)) {
            return '';
        }
        // Collapse control characters / newlines so values are safe inside <meta content="…">
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';

        return mb_substr(trim($clean), 0, $max);
    }
}
