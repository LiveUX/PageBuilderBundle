<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Twig\Components;

use LiveUX\PageBuilderBundle\Diff\BlockTreeDiffer;
use LiveUX\PageBuilderBundle\Exception\PageBuilderException;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageMeta;
use LiveUX\PageBuilderBundle\Model\PageSchedule;
use LiveUX\PageBuilderBundle\Model\Revision;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * Secondary Studio capabilities extracted from PageEditorComponent to keep class & method complexity low:
 * page-level SEO meta, scheduled publish, shareable draft preview links, page copy, saved sections, and revision diffs.
 */
trait PageEditorUtilitiesTrait
{
    #[LiveProp]
    public string $metaJson = '{}';

    #[LiveProp]
    public ?string $scheduledAt = null;

    #[LiveProp(writable: true)]
    public bool $showSeo = false;

    #[LiveProp(writable: true)]
    public bool $showSchedule = false;

    #[LiveProp(writable: true)]
    public bool $showCopy = false;

    #[LiveProp(writable: true)]
    public ?string $comparingRevisionId = null;

    public ?string $previewUrl = null;

    #[LiveAction]
    public function toggleSeo(): void
    {
        $this->denyUnlessViewable();
        $this->showSeo = !$this->showSeo;
    }

    #[LiveAction]
    public function toggleSchedule(): void
    {
        $this->denyUnlessViewable();
        $this->showSchedule = !$this->showSchedule;
    }

    #[LiveAction]
    public function toggleCopy(): void
    {
        $this->denyUnlessViewable();
        $this->showCopy = !$this->showCopy;
    }

    /**
     * @return array{title: string, description: string, ogImage: string, noindex: bool}
     */
    public function getPageMeta(): array
    {
        $decoded = json_decode($this->metaJson, true);
        $normalized = is_array($decoded) ? PageMeta::normalize($decoded) : [];

        return [
            'title' => (string) ($normalized['title'] ?? ''),
            'description' => (string) ($normalized['description'] ?? ''),
            'ogImage' => (string) ($normalized['ogImage'] ?? ''),
            'noindex' => ($normalized['noindex'] ?? false) === true,
        ];
    }

    #[LiveAction]
    public function updatePageMeta(#[LiveArg] string $key, #[LiveArg] string $value): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        if (!in_array($key, ['title', 'description', 'ogImage', 'noindex'], true)) {
            return;
        }

        $meta = $this->getPageMeta();
        $meta[$key] = $key === 'noindex' ? ($value === '1' || $value === 'true') : $value;
        $this->loadPageMeta($meta);
        $normalized = $this->getPageMeta();
        if ($key !== 'noindex' && $normalized[$key] !== $value) {
            $this->bumpControlRev('seo:' . $key);
        }
        $this->refreshDirtyState();
    }

    #[LiveAction]
    public function schedulePublish(#[LiveArg] string $publishAt): void
    {
        $this->denyUnless(PageBuilderPermissions::PUBLISH);
        $this->errorMessage = null;

        $report = $this->getAuditReport();
        if ($report->hasErrors()) {
            $this->errorMessage = sprintf('Schedule blocked: %d critical audit error(s) found.', $report->countBySeverity('error'));

            return;
        }

        $parser = $this->dateTimeParser();
        $moment = $parser->parse($publishAt);
        if (!$moment instanceof \DateTimeImmutable) {
            $this->errorMessage = 'Please select a valid future publish date and time.';

            return;
        }

        if ($moment <= $parser->now()) {
            $this->errorMessage = 'Scheduled publish time must be in the future.';

            return;
        }

        try {
            $doc = $this->pageManager->schedulePublish(
                key: $this->pageKey(),
                publishAt: $moment,
                blocks: $this->getBlockInstances(),
                meta: $this->getPageMeta(),
                by: $this->currentUsername(),
                expectedVersion: $this->version,
            );
            $this->version = $doc->version;
            $this->scheduledAt = $this->formatScheduleInput($doc->schedule);
            if (($this->scheduledAt ?? '') !== $publishAt) {
                $this->bumpControlRev('schedule');
            }
            $this->savedBlocksHash = $this->computeStateHash();
            $this->hasUnsavedChanges = false;
            $this->flashMessage = sprintf('Scheduled publish for %s.', $moment->setTimezone($parser->getTimezone())->format('Y-m-d H:i'));
        } catch (PageConflictException $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    #[LiveAction]
    public function cancelSchedule(): void
    {
        $this->denyUnless(PageBuilderPermissions::PUBLISH);
        $this->errorMessage = null;

        try {
            $promoted = $this->pageManager->publishDueSchedules(only: $this->pageKey());
            if ($promoted !== []) {
                $latest = $this->pageManager->load($this->pageKey());
                if ($latest !== null) {
                    $this->version = $latest->version;
                }
                $this->scheduledAt = null;
                $this->bumpControlRev('schedule');
                $this->flashMessage = 'Scheduled publish was already due and is now live.';

                return;
            }

            $doc = $this->pageManager->cancelSchedule(
                key: $this->pageKey(),
                expectedVersion: $this->version,
                by: $this->currentUsername(),
            );
            $this->version = $doc->version;
            $this->scheduledAt = null;
            $this->bumpControlRev('schedule');
            $this->flashMessage = 'Scheduled publish cancelled.';
        } catch (PageConflictException $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    public function isPreviewAvailable(): bool
    {
        return $this->previewTokens !== null
            && $this->resolveValidPreviewBaseUrl() !== null;
    }

    #[LiveAction]
    public function generatePreviewLink(): void
    {
        $this->denyUnlessViewable();
        $this->errorMessage = null;
        $this->previewUrl = null;

        $baseUrl = $this->resolveValidPreviewBaseUrl();
        if ($baseUrl === null || $this->previewTokens === null) {
            $this->errorMessage = 'Preview URL is not configured for this page (set liveux_page_builder.preview.url_patterns).';

            return;
        }

        try {
            $token = $this->previewTokens->generateToken($this->pageKey(), $this->previewTtlSeconds);
        } catch (\InvalidArgumentException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $hashPos = strpos($baseUrl, '#');
        $beforeHash = $hashPos !== false ? substr($baseUrl, 0, $hashPos) : $baseUrl;
        $fragment = $hashPos !== false ? substr($baseUrl, $hashPos) : '';
        $separator = (str_ends_with($beforeHash, '?') || str_ends_with($beforeHash, '&'))
            ? ''
            : (str_contains($beforeHash, '?') ? '&' : '?');
        $this->previewUrl = $beforeHash . $separator . PreviewContext::QUERY_PARAM . '=' . rawurlencode($token) . $fragment;
        $this->flashMessage = $this->hasUnsavedChanges
            ? 'Preview link created. Save Draft first if you want unsaved edits to appear in the preview.'
            : 'Preview link created.';
    }

    private function resolveValidPreviewBaseUrl(): ?string
    {
        $raw = $this->previewUrlResolver?->resolvePageUrl($this->pageKey());
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || !(new LinkValidator())->isSafe($trimmed)) {
            return null;
        }

        $hashPos = strpos($trimmed, '#');
        $beforeHash = $hashPos !== false ? substr($trimmed, 0, $hashPos) : $trimmed;
        if ($beforeHash === '' || (!str_starts_with($beforeHash, '/') && preg_match('~^https?://~i', $beforeHash) !== 1)) {
            return null;
        }

        return $trimmed;
    }

    #[LiveAction]
    public function copyPage(
        #[LiveArg] string $targetCode,
        #[LiveArg] string $targetLocale = '',
        #[LiveArg] string $targetTheme = '',
        #[LiveArg] string $targetChannel = '',
    ): void {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $this->errorMessage = null;

        $cleanCode = str_starts_with(strtolower(trim($targetCode)), '__pb_')
            ? ''
            : PageKey::sanitizeSegment($targetCode, '', 64);
        if ($cleanCode === '') {
            $this->errorMessage = 'Please enter a valid target page code.';

            return;
        }

        $targetKey = new PageKey(
            code: $cleanCode,
            locale: $targetLocale !== '' ? PageKey::sanitizeSegment($targetLocale, $this->locale, 24) : $this->locale,
            theme: $targetTheme !== '' ? PageKey::sanitizeSegment($targetTheme, $this->theme, 48) : $this->theme,
            channel: $targetChannel !== '' ? PageKey::sanitizeSegment($targetChannel, $this->channel, 48) : $this->channel,
        );

        $canUseRawHtml = $this->canUseRawHtml();
        $seenIds = [];
        $totalBlocks = 0;
        try {
            $this->pageManager->copyPage(
                from: $this->pageKey(),
                to: $targetKey,
                by: $this->currentUsername(),
                blockTransform: function (BlockInstance $b) use ($canUseRawHtml, &$seenIds, &$totalBlocks): BlockInstance {
                    $clonedRaw = $this->cloneRawBlock($this->upgradeBlockTree($b)->toArray());
                    $sanitized = $this->sanitizeImportedRawBlock(
                        $clonedRaw,
                        $canUseRawHtml,
                        0,
                        $seenIds,
                        $totalBlocks,
                    );
                    if ($sanitized === null) {
                        throw new PageBuilderException(sprintf('Cannot copy page: exceeds maximum of %d total blocks.', self::MAX_TOTAL_BLOCKS));
                    }

                    return BlockInstance::fromArray($sanitized);
                },
                sourceBlocks: $this->getBlockInstances(),
                sourceMeta: $this->getPageMeta(),
            );
            $this->showCopy = false;
            $this->flashMessage = sprintf('Copied page to "%s".', $targetKey->toString());
        } catch (PageBuilderException $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    /**
     * @return list<BlockInstance>
     */
    public function getSavedSections(): array
    {
        $this->denyUnlessViewable();

        return $this->pageManager->listSections();
    }

    #[LiveAction]
    public function saveBlockAsSection(#[LiveArg] string $blockId, #[LiveArg] string $name = ''): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $this->errorMessage = null;

        $raw = $this->findRawBlockById($this->readBlocks(), $blockId);
        if ($raw === null) {
            $this->errorMessage = 'Block not found.';

            return;
        }

        $sanitizedRaw = $this->sanitizeSingleBlockTree($this->cloneRawBlock($raw), $this->canUseRawHtml(), 0);
        $cloned = BlockInstance::fromArray($sanitizedRaw);
        $sectionName = trim($name) !== '' ? trim($name) : $this->getBlockLabel($cloned->type);

        try {
            $saved = $this->pageManager->saveSection($cloned, $sectionName, $this->currentUsername());
            $this->flashMessage = sprintf('Saved section "%s".', $saved->note);
        } catch (PageBuilderException $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    #[LiveAction]
    public function insertSection(#[LiveArg] string $sectionId): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $this->errorMessage = null;

        $section = $this->findSavedSection($sectionId);
        if ($section === null) {
            $this->errorMessage = 'Saved section not found.';

            return;
        }

        $blocks = $this->readBlocks();
        if (count($blocks) >= 200) {
            $this->errorMessage = 'Maximum of 200 top-level blocks per page reached.';

            return;
        }

        $raw = $this->cloneRawBlock($section->toArray());
        $raw['note'] = '';
        $upgraded = $this->upgradeBlockTree(BlockInstance::fromArray($raw))->toArray();
        $sanitized = $this->sanitizeSingleBlockTree($upgraded, $this->canUseRawHtml(), 0);
        if (($this->countTotalBlocks($blocks) + $this->countTotalBlocks([$sanitized])) > self::MAX_TOTAL_BLOCKS) {
            $this->errorMessage = sprintf('Maximum of %d total blocks per page reached.', self::MAX_TOTAL_BLOCKS);

            return;
        }

        $blocks[] = $sanitized;
        if (!$this->writeBlocks($blocks)) {
            return;
        }
        $this->selectedBlockId = (string) ($sanitized['id'] ?? '');
        $this->flashMessage = sprintf('Inserted section "%s".', $section->note !== '' ? $section->note : $this->getBlockLabel($section->type));
    }

    #[LiveAction]
    public function deleteSection(#[LiveArg] string $sectionId): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $this->errorMessage = null;
        try {
            $this->pageManager->deleteSection($sectionId, $this->currentUsername());
            $this->flashMessage = 'Removed saved section.';
        } catch (PageBuilderException $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    #[LiveAction]
    public function compareRevision(#[LiveArg] string $revisionId): void
    {
        $this->denyUnlessViewable();
        $cleanId = $this->normalizeBoundedId($revisionId, 64);
        $this->comparingRevisionId = ($cleanId === null || $this->comparingRevisionId === $cleanId)
            ? null
            : $cleanId;
    }

    /**
     * @return array{revision: Revision, entries: list<array{status: string, id: string, type: string, label: string, fields: list<string>}>}|null
     */
    public function getRevisionDiff(): ?array
    {
        $this->denyUnlessViewable();
        $this->comparingRevisionId = $this->normalizeBoundedId($this->comparingRevisionId, 64);
        if ($this->comparingRevisionId === null) {
            return null;
        }

        $revision = $this->pageManager->findRevision($this->pageKey(), $this->comparingRevisionId);
        if ($revision === null) {
            return null;
        }

        $differ = $this->differ ?? new BlockTreeDiffer();
        $normalizedOld = array_map(fn (BlockInstance $b): BlockInstance => $this->normalizeBlockForDiff($this->upgradeBlockTree($b)), $revision->blocks);
        $normalizedNew = array_map(fn (BlockInstance $b): BlockInstance => $this->normalizeBlockForDiff($b), $this->getBlockInstances());
        $entries = [];
        foreach ($differ->diff($normalizedOld, $normalizedNew) as $entry) {
            $entries[] = [
                'status' => $entry['status'],
                'id' => $entry['id'],
                'type' => $entry['type'],
                'label' => $this->getBlockLabel($entry['type']),
                'fields' => $entry['fields'],
            ];
        }

        return [
            'revision' => $revision,
            'entries' => $entries,
        ];
    }

    private function normalizeBlockForDiff(BlockInstance $block, int $depth = 0): BlockInstance
    {
        $data = $block->data;
        if ($this->blockRegistry->has($block->type)) {
            foreach ($this->blockRegistry->get($block->type)->getSchema()->getFields() as $field) {
                if ($field->type === \LiveUX\PageBuilderBundle\Schema\FieldType::ENTITY_PICKER && array_key_exists($field->name, $data)) {
                    $data[$field->name] = \LiveUX\PageBuilderBundle\Registry\EntityPickerRegistry::sanitizeIds($data[$field->name]);
                }
            }
        }

        $slots = $block->slots;
        if ($depth < 6 && $slots !== []) {
            $normalizedSlots = [];
            foreach ($slots as $slotName => $children) {
                $normalizedSlots[$slotName] = array_map(
                    fn (BlockInstance $child): BlockInstance => $this->normalizeBlockForDiff($child, $depth + 1),
                    $children,
                );
            }
            $slots = $normalizedSlots;
        }

        return new BlockInstance(
            id: $block->id,
            type: $block->type,
            schemaVersion: $block->schemaVersion,
            active: $block->active,
            data: $data,
            slots: $slots,
            style: $block->style,
            visibility: $block->visibility,
            schedule: $block->schedule,
            locked: $block->locked,
            globalRef: $block->globalRef,
            note: $block->note,
        );
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function loadPageMeta(array $meta): void
    {
        $normalized = PageMeta::normalize($meta);
        $this->metaJson = json_encode(
            $normalized !== [] ? $normalized : new \stdClass(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    private function formatScheduleInput(?PageSchedule $schedule): ?string
    {
        if ($schedule === null) {
            return null;
        }

        return $schedule->publishAt
            ->setTimezone($this->dateTimeParser()->getTimezone())
            ->format('Y-m-d\TH:i');
    }

    private function findSavedSection(string $sectionId): ?BlockInstance
    {
        foreach ($this->pageManager->listSections() as $section) {
            if ($section->id === $sectionId) {
                return $section;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     *
     * @return array<string, mixed>|null
     */
    private function findRawBlockById(array $blocks, string $blockId, int $depth = 0): ?array
    {
        foreach ($blocks as $raw) {
            if (($raw['id'] ?? '') === $blockId) {
                return $raw;
            }
            if ($depth < $this->maxSlotDepth && isset($raw['slots']) && is_array($raw['slots'])) {
                foreach ($raw['slots'] as $children) {
                    if (!is_array($children)) {
                        continue;
                    }
                    $found = $this->findRawBlockById($children, $blockId, $depth + 1);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }
}
