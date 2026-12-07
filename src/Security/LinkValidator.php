<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Security;

final class LinkValidator
{
    public function isSafe(?string $url): bool
    {
        if ($url === null) {
            return true;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        $trimmed = trim($url);
        if ($trimmed === '' || $trimmed === '#') {
            return true;
        }

        if (str_contains($trimmed, '\\')) {
            return false;
        }

        if (str_starts_with($trimmed, '/')) {
            return !str_starts_with($trimmed, '//');
        }

        if (str_starts_with($trimmed, '#')) {
            return preg_match('/^#[A-Za-z0-9_-]+$/', $trimmed) === 1;
        }

        if (preg_match('/^tel:[+]?[0-9][0-9().\s-]{1,30}$/i', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/^mailto:[^\/\s][^?\s]*(?:\?[^\s]*)?$/i', $trimmed) === 1) {
            return true;
        }

        $scheme = parse_url($trimmed, PHP_URL_SCHEME);
        if (!is_string($scheme) || $scheme === '') {
            return false;
        }

        $lowerScheme = strtolower($scheme);
        if ($lowerScheme === 'http' || $lowerScheme === 'https') {
            $host = parse_url($trimmed, PHP_URL_HOST);

            return preg_match('~^https?://~i', $trimmed) === 1 && is_string($host) && $host !== '';
        }

        return false;
    }

    public function sanitize(?string $url): string
    {
        if ($url === null) {
            return '';
        }

        $trimmed = trim($url);

        return $this->isSafe($trimmed) ? $trimmed : '';
    }
}
