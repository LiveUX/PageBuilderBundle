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

        $trimmed = trim($url, " \t\r\n");
        if (preg_match('/[\x00-\x1F\x7F<>"\'`]/', $trimmed) === 1) {
            return false;
        }

        if ($trimmed === '' || $trimmed === '#') {
            return true;
        }

        if (str_contains($trimmed, '\\')) {
            return false;
        }

        if (str_starts_with($trimmed, '/')) {
            return !str_starts_with($trimmed, '//');
        }

        if (str_starts_with($trimmed, '?')) {
            return preg_match('/\s/', $trimmed) !== 1;
        }

        if (str_starts_with($trimmed, '#')) {
            return preg_match('/^#[A-Za-z0-9_.:%-]+$/', $trimmed) === 1;
        }

        if (preg_match('/^tel:[+]?[0-9][0-9().\s-]{1,30}$/i', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/^mailto:[^\/?\s]+(?:\?[^\s]*)?$/i', $trimmed) === 1) {
            return true;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = $parts['scheme'] ?? null;
        if (!is_string($scheme) || $scheme === '') {
            return false;
        }

        $lowerScheme = strtolower($scheme);
        if ($lowerScheme === 'http' || $lowerScheme === 'https') {
            if (preg_match('/\s/', $trimmed) === 1 || isset($parts['user']) || isset($parts['pass'])) {
                return false;
            }
            $host = $parts['host'] ?? null;

            return preg_match('~^https?://~i', $trimmed) === 1
                && is_string($host)
                && self::isValidHttpHost($host);
        }

        return false;
    }

    public static function isValidHttpHost(string $host): bool
    {
        if ($host === '') {
            return false;
        }

        if (str_starts_with($host, '[')) {
            return str_ends_with($host, ']')
                && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return trim($host, '.') !== ''
            && preg_match('/[\s<>"\'`@\/\\\\[\]:]/', $host) !== 1;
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
