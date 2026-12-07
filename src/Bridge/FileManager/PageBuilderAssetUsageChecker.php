<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Bridge\FileManager;

use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Usage\AssetUsageCheckerInterface;
use LiveUX\FileManagerBundle\Usage\AssetUsageReference;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Service\PageManager;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Auto-registered when liveux/file-manager-bundle is installed.
 * Warns administrators before deleting an image that is referenced inside PageBuilder blocks.
 */
final class PageBuilderAssetUsageChecker implements AssetUsageCheckerInterface
{
    public function __construct(
        private readonly PageManager $pageManager,
        private readonly ?UrlGeneratorInterface $urlGenerator = null,
    ) {
    }

    public function findUsages(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $path,
        bool $isFolder = false,
    ): array {
        $candidates = $this->buildCandidateRefIds($volume, $path);
        $seen = [];
        $refs = [];

        foreach ($candidates as $candidate) {
            foreach ($this->pageManager->findUsages('media', $candidate, $isFolder) as $usage) {
                $dedupeKey = $usage->pageKey . '|' . $usage->status . '|' . $usage->blockId;
                if (isset($seen[$dedupeKey])) {
                    continue;
                }
                $seen[$dedupeKey] = true;

                $refs[] = new AssetUsageReference(
                    label: sprintf('%s (%s) > %s', $usage->pageKey, $usage->status, $usage->blockType),
                    type: 'PageBuilder',
                    entityId: $usage->pageKey . '#' . $usage->blockId,
                    editUrl: $this->resolveEditUrl($usage->pageKey),
                );
            }
        }

        return $refs;
    }

    /**
     * @return list<string>
     */
    private function buildCandidateRefIds(VolumeConfig $volume, string $path): array
    {
        $rel = ltrim(trim($path), '/');
        $candidates = [];
        if ($rel !== '') {
            $candidates[$rel] = $rel;
        }

        $prefix = trim($volume->urlPrefix ?? '');
        if ($prefix !== '') {
            $prefixed = ltrim(rtrim($prefix, '/') . ($rel !== '' ? '/' . $rel : ''), '/');
            if ($prefixed !== '') {
                $candidates[$prefixed] = $prefixed;
            }
        }

        return array_values($candidates);
    }

    private function resolveEditUrl(string $rawPageKey): ?string
    {
        if ($this->urlGenerator === null) {
            return null;
        }

        $key = PageKey::fromString($rawPageKey);
        if ($key->isInternal()) {
            return null;
        }

        try {
            return $this->urlGenerator->generate('liveux_page_builder_studio_edit', [
                'code' => $key->code,
                'locale' => $key->locale,
                'theme' => $key->theme,
                'channel' => $key->channel,
            ]);
        } catch (RoutingException) {
            return null;
        }
    }
}
