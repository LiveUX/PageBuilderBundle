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

        foreach ($this->pageManager->findUsagesMany('media', $candidates, $isFolder) as $usage) {
            $dedupeKey = $usage->pageKey . '|' . $usage->status . '|' . $usage->blockId;
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $parsedKey = PageKey::fromString($usage->pageKey);
            $label = $parsedKey->isInternal()
                ? sprintf('Saved Sections > %s', $usage->blockType)
                : sprintf('%s (%s) > %s', $usage->pageKey, $usage->status, $usage->blockType);

            $refs[] = new AssetUsageReference(
                label: $label,
                type: 'PageBuilder',
                entityId: $usage->pageKey . '#' . $usage->blockId,
                editUrl: $this->resolveEditUrl($usage->pageKey),
            );
        }

        return $refs;
    }

    /**
     * @return list<string>
     */
    private function buildCandidateRefIds(VolumeConfig $volume, string $path): array
    {
        $rel = trim(trim($path), '/');
        if ($rel === '') {
            return [];
        }

        $encodedRel = implode('/', array_map('rawurlencode', explode('/', $rel)));
        $spaceEncodedRel = str_replace([' ', ','], ['%20', '%2C'], $rel);

        $variants = array_values(array_unique(array_filter(
            [$rel, $encodedRel, $spaceEncodedRel],
            static fn (string $v): bool => $v !== '',
        )));

        $prefix = trim($volume->urlPrefix ?? '');
        $cleanPrefix = trim($prefix, '/');
        $prefixes = [];
        if ($cleanPrefix !== '') {
            $prefixes[] = $cleanPrefix;
            if (preg_match('~^https?://~i', $cleanPrefix) === 1) {
                $urlPath = trim((string) parse_url($cleanPrefix, PHP_URL_PATH), '/');
                if ($urlPath !== '' && $urlPath !== $cleanPrefix) {
                    $prefixes[] = $urlPath;
                } elseif ($urlPath === '') {
                    $prefixes[] = '';
                }
            }
        } else {
            $prefixes[] = '';
        }

        $candidates = [];
        foreach ($prefixes as $pfx) {
            foreach ($variants as $variant) {
                $candidate = $pfx !== '' ? $pfx . '/' . $variant : $variant;
                if ($candidate !== '') {
                    $candidates[$candidate] = $candidate;
                }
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
