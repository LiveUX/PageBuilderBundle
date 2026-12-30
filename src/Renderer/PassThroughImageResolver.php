<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Renderer;

use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

final class PassThroughImageResolver implements ImageUrlResolverInterface
{
    public function resolve(?string $path, ?string $preset = null): ?string
    {
        if ($path === null || preg_match('/[\x00-\x1F\x7F<>"\'`]/', $path) === 1) {
            return null;
        }

        $trimmed = trim($path);
        if ($trimmed === '' || str_contains($trimmed, '\\') || str_contains($trimmed, '..')) {
            return null;
        }

        if (str_starts_with($trimmed, '//')) {
            return null;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = $parts['scheme'] ?? null;
        if (is_string($scheme) && $scheme !== '') {
            $host = $parts['host'] ?? null;
            if (preg_match('/\s/', $trimmed) === 1 || isset($parts['user']) || isset($parts['pass'])) {
                return null;
            }

            return (preg_match('~^https?://~i', $trimmed) === 1 && is_string($host) && LinkValidator::isValidHttpHost($host))
                ? $trimmed
                : null;
        }

        if (str_contains($trimmed, ':')) {
            return null;
        }

        $encoded = str_replace([' ', ','], ['%20', '%2C'], $trimmed);
        if (str_starts_with($encoded, '/')) {
            return $encoded;
        }

        return '/' . $encoded;
    }
}
