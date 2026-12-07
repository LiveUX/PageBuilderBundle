<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Renderer;

use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;

final class PassThroughImageResolver implements ImageUrlResolverInterface
{
    public function resolve(?string $path, ?string $preset = null): ?string
    {
        if ($path === null || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }

        $trimmed = trim($path);
        if ($trimmed === '' || str_contains($trimmed, '\\') || str_contains($trimmed, '..')) {
            return null;
        }

        if (str_starts_with($trimmed, '//')) {
            return null;
        }

        $scheme = parse_url($trimmed, PHP_URL_SCHEME);
        if (is_string($scheme) && $scheme !== '') {
            $host = parse_url($trimmed, PHP_URL_HOST);

            return (preg_match('~^https?://~i', $trimmed) === 1 && is_string($host) && $host !== '')
                ? $trimmed
                : null;
        }

        if (str_starts_with($trimmed, '/')) {
            return $trimmed;
        }

        return '/' . $trimmed;
    }
}
