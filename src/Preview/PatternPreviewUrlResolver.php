<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Preview;

use LiveUX\PageBuilderBundle\Contract\PreviewUrlResolverInterface;
use LiveUX\PageBuilderBundle\Model\PageKey;

/**
 * Config-driven page URL mapping:
 *
 *   liveux_page_builder:
 *       preview:
 *           url_patterns:
 *               home: '/'
 *               '*': '/page/{code}'
 *
 * Placeholders: {code}, {locale}, {theme}, {channel}. Exact code wins over '*'.
 */
final class PatternPreviewUrlResolver implements PreviewUrlResolverInterface
{
    /**
     * @param array<string, string> $patterns
     */
    public function __construct(
        private readonly array $patterns = [],
    ) {
    }

    public function resolvePageUrl(PageKey $key): ?string
    {
        if ($key->isInternal()) {
            return null;
        }

        $pattern = $this->patterns[$key->code]
            ?? $this->patterns[str_replace('-', '_', $key->code)]
            ?? $this->patterns['*']
            ?? null;
        if (!is_string($pattern) || trim($pattern) === '') {
            return null;
        }

        return strtr(trim($pattern), [
            '{code}' => rawurlencode($key->code),
            '{locale}' => rawurlencode($key->locale),
            '{theme}' => rawurlencode($key->theme),
            '{channel}' => rawurlencode($key->channel),
        ]);
    }
}
