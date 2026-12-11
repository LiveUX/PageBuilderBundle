<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Renderer;

use LiveUX\PageBuilderBundle\Contract\TemplateResolverInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;

/**
 * 3-step zero-assumption template fallback chain with in-memory memoization:
 * 1. Application override: @LiveUXPageBuilder/blocks/{preset}/{shortName}.html.twig
 * 2. Core preset template
 * 3. Core guaranteed default fallback
 */
final class DefaultTemplateResolver implements TemplateResolverInterface, ResetInterface
{
    /** @var array<string, string> */
    private array $resolvedCache = [];

    public function __construct(
        private readonly Environment $twig,
        private readonly string $uiPreset = 'default',
    ) {
    }

    public function reset(): void
    {
        $this->resolvedCache = [];
    }

    public function resolveBlockTemplate(string $blockType, BlockContext $context): string
    {
        $cacheKey = $this->uiPreset . '::' . $blockType;
        if (isset($this->resolvedCache[$cacheKey])) {
            return $this->resolvedCache[$cacheKey];
        }

        $shortName = str_replace('.', '/', $blockType);
        if (preg_match('/^[a-zA-Z0-9_\/-]+$/', $shortName) !== 1 || str_contains($shortName, '..')) {
            return $this->resolvedCache[$cacheKey] = '@LiveUXPageBuilder/blocks/default/fallback.html.twig';
        }

        $loader = $this->twig->getLoader();
        $safePreset = preg_match('/^[a-zA-Z0-9_-]+$/', $this->uiPreset) === 1 ? $this->uiPreset : 'default';

        $candidates = [];
        if ($safePreset !== 'default') {
            $candidates[] = sprintf('page_builder/blocks/%s/%s.html.twig', $safePreset, $shortName);
        }
        $candidates[] = sprintf('page_builder/blocks/%s.html.twig', $shortName);
        if ($safePreset !== 'default') {
            $candidates[] = sprintf('@LiveUXPageBuilder/blocks/%s/%s.html.twig', $safePreset, $shortName);
        }
        $candidates[] = sprintf('@LiveUXPageBuilder/blocks/default/%s.html.twig', $shortName);
        $candidates[] = '@LiveUXPageBuilder/blocks/default/fallback.html.twig';

        foreach ($candidates as $candidate) {
            if ($loader->exists($candidate)) {
                return $this->resolvedCache[$cacheKey] = $candidate;
            }
        }

        return $this->resolvedCache[$cacheKey] = '@LiveUXPageBuilder/blocks/default/fallback.html.twig';
    }
}
