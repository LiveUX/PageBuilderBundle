<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Auditor\Rule;

use LiveUX\PageBuilderBundle\Attribute\AsPageAuditRule;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\PageAuditRuleInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;

#[AsPageAuditRule(priority: 30)]
final class MediaAndCtaAuditRule implements PageAuditRuleInterface
{
    public const string CODE_MISSING_ALT = 'media.missing_alt';
    public const string CODE_ORPHAN_CTA = 'cta.orphan_label';
    public const string CODE_EMPTY_BLOCK = 'block.empty_content';
    public const string CODE_DUPLICATE_AB_KEY = 'ab_test.duplicate_key';
    public const string CODE_EMPTY_SELECT_OPTIONS = 'form.empty_select_options';

    public function __construct(
        private readonly ?BlockRegistry $blockRegistry = null,
    ) {
    }

    public function audit(PageKey $pageKey, array $blocks): array
    {
        $issues = [];
        $seenAbKeys = [];

        foreach ($blocks as $block) {
            $this->inspectBlock($block, $issues, $seenAbKeys);
        }

        return $issues;
    }

    /**
     * @param list<AuditIssue>   $issues
     * @param array<string, int> $seenAbKeys
     */
    private function inspectBlock(BlockInstance $block, array &$issues, array &$seenAbKeys, int $depth = 0): void
    {
        if ($depth > 6 || !$block->active) {
            return;
        }

        $effectiveBlock = $this->withSchemaDefaults($this->upgradeBlock($block));

        match ($effectiveBlock->type) {
            'core.hero_slider' => $this->auditHeroSlider($effectiveBlock, $issues),
            'core.image_banner' => $this->auditImageBanner($effectiveBlock, $issues),
            'core.cta' => $this->auditCta($effectiveBlock, $issues),
            'core.logo_cloud' => $this->auditLogoCloud($effectiveBlock, $issues),
            'core.ab_test' => $this->auditAbTest($effectiveBlock, $issues, $seenAbKeys),
            'core.form' => $this->auditForm($effectiveBlock, $issues),
            default => null,
        };

        $definedSlots = $this->resolveDefinedSlots($effectiveBlock);
        foreach ($effectiveBlock->slots as $slotName => $children) {
            if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                continue;
            }
            foreach ($children as $child) {
                $this->inspectBlock($child, $issues, $seenAbKeys, $depth + 1);
            }
        }
    }

    private function upgradeBlock(BlockInstance $block): BlockInstance
    {
        if ($this->blockRegistry === null || !$this->blockRegistry->has($block->type)) {
            return $block;
        }
        $handler = $this->blockRegistry->get($block->type);
        if (!$handler instanceof BlockUpgraderInterface) {
            return $block;
        }
        $meta = $this->blockRegistry->getMetadata($block->type);
        if ($meta === null || $block->schemaVersion >= $meta->schemaVersion) {
            return $block;
        }

        return $block->withUpgradedData($handler->upgrade($block->data, $block->schemaVersion), $meta->schemaVersion);
    }

    private function withSchemaDefaults(BlockInstance $block): BlockInstance
    {
        if ($this->blockRegistry === null || !$this->blockRegistry->has($block->type)) {
            return $block;
        }

        $defaults = $this->blockRegistry->get($block->type)->getDefaultData();
        if ($defaults === []) {
            return $block;
        }

        $merged = $defaults;
        foreach ($block->data as $k => $v) {
            $merged[$k] = $v;
        }

        return $merged === $block->data ? $block : $block->withData($merged);
    }

    /**
     * @return list<string>|null
     */
    private function resolveDefinedSlots(BlockInstance $block): ?array
    {
        if ($this->blockRegistry === null || !$this->blockRegistry->has($block->type)) {
            return null;
        }
        $handler = $this->blockRegistry->get($block->type);
        if (!$handler instanceof SlotContainerInterface) {
            return null;
        }

        return array_keys($handler->getSlotDefinitions($block));
    }

    /**
     * @param list<AuditIssue> $issues
     */
    private function auditForm(BlockInstance $block, array &$issues): void
    {
        $fields = is_array($block->data['fields'] ?? null) ? $block->data['fields'] : [];
        foreach ($fields as $idx => $item) {
            if (!is_array($item) || self::scalarString($item['type'] ?? null) !== 'select') {
                continue;
            }
            $opts = array_values(array_filter(
                array_map('trim', explode(',', self::scalarString($item['options'] ?? null))),
                static fn (string $v): bool => $v !== '',
            ));
            if ($opts === []) {
                $label = self::scalarString($item['label'] ?? $item['name'] ?? null);
                $issues[] = new AuditIssue(
                    severity: AuditIssue::SEVERITY_WARNING,
                    code: self::CODE_EMPTY_SELECT_OPTIONS,
                    message: sprintf('Form select field "%s" (#%d) has no choices configured.', $label !== '' ? $label : 'select', (int) $idx + 1),
                    blockId: $block->id,
                );
            }
        }
    }

    /**
     * @param list<AuditIssue> $issues
     */
    private function auditHeroSlider(BlockInstance $block, array &$issues): void
    {
        $slides = is_array($block->data['slides'] ?? null) ? $block->data['slides'] : [];
        if ($slides === []) {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_INFO,
                code: self::CODE_EMPTY_BLOCK,
                message: 'Hero slider has no slides configured.',
                blockId: $block->id,
            );

            return;
        }

        $activeCount = 0;
        foreach ($slides as $idx => $slide) {
            if (!is_array($slide)) {
                continue;
            }
            $isActive = filter_var($slide['active'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
            if (!$isActive) {
                continue;
            }
            ++$activeCount;
            $hasImage = self::scalarString($slide['desktopImage'] ?? null) !== '';
            $hasMobileImage = self::scalarString($slide['mobileImage'] ?? null) !== '';
            $hasTitle = self::scalarString($slide['title'] ?? null) !== '';
            $hasSubtitle = self::scalarString($slide['subtitle'] ?? null) !== '';
            $ctaLabel = self::scalarString($slide['ctaLabel'] ?? null);
            $ctaUrl = self::scalarString($slide['ctaUrl'] ?? null);
            if (!$hasImage && !$hasMobileImage && !$hasTitle && !$hasSubtitle && $ctaLabel === '') {
                $issues[] = new AuditIssue(
                    severity: AuditIssue::SEVERITY_INFO,
                    code: self::CODE_EMPTY_BLOCK,
                    message: sprintf('Hero slide #%d is completely empty and has no image or text.', (int) $idx + 1),
                    blockId: $block->id,
                );
                continue;
            }

            $hasAlt = self::scalarString($slide['alt'] ?? null) !== '' || $hasTitle;
            if (($hasImage || $hasMobileImage) && !$hasAlt) {
                $issues[] = new AuditIssue(
                    severity: AuditIssue::SEVERITY_WARNING,
                    code: self::CODE_MISSING_ALT,
                    message: sprintf('Hero slide #%d has an image without alt text or title fallback.', (int) $idx + 1),
                    blockId: $block->id,
                );
            }

            if ($ctaLabel !== '' && $ctaUrl === '') {
                $issues[] = new AuditIssue(
                    severity: AuditIssue::SEVERITY_WARNING,
                    code: self::CODE_ORPHAN_CTA,
                    message: sprintf('Hero slide #%d defines CTA label "%s" without a link URL.', (int) $idx + 1, $ctaLabel),
                    blockId: $block->id,
                );
            }
        }

        if ($activeCount === 0) {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_INFO,
                code: self::CODE_EMPTY_BLOCK,
                message: 'Hero slider has no active slides configured.',
                blockId: $block->id,
            );
        }
    }

    /**
     * @param list<AuditIssue> $issues
     */
    private function auditImageBanner(BlockInstance $block, array &$issues): void
    {
        $desktopImage = self::scalarString($block->data['desktopImage'] ?? null);
        $mobileImage = self::scalarString($block->data['mobileImage'] ?? null);
        if ($desktopImage === '' && $mobileImage === '') {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_INFO,
                code: self::CODE_EMPTY_BLOCK,
                message: 'Image banner has no desktop or mobile image configured.',
                blockId: $block->id,
            );

            return;
        }

        $alt = self::scalarString($block->data['alt'] ?? null);
        $caption = self::scalarString($block->data['caption'] ?? null);
        if ($alt === '' && $caption === '') {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_WARNING,
                code: self::CODE_MISSING_ALT,
                message: 'Image banner defines an image without alt text or caption.',
                blockId: $block->id,
            );
        }
    }

    /**
     * @param list<AuditIssue> $issues
     */
    private function auditCta(BlockInstance $block, array &$issues): void
    {
        $label = self::scalarString($block->data['buttonLabel'] ?? null);
        $url = self::scalarString($block->data['buttonUrl'] ?? null);
        if ($label !== '' && $url === '') {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_WARNING,
                code: self::CODE_ORPHAN_CTA,
                message: sprintf('CTA block defines button label "%s" without a destination URL.', $label),
                blockId: $block->id,
            );
        }
    }

    /**
     * @param list<AuditIssue> $issues
     */
    private function auditLogoCloud(BlockInstance $block, array &$issues): void
    {
        $items = is_array($block->data['items'] ?? null) ? $block->data['items'] : [];
        foreach ($items as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $imageUrl = self::scalarString($item['image'] ?? $item['imageUrl'] ?? null);
            $name = self::scalarString($item['name'] ?? null);
            if ($imageUrl !== '' && $name === '') {
                $issues[] = new AuditIssue(
                    severity: AuditIssue::SEVERITY_WARNING,
                    code: self::CODE_MISSING_ALT,
                    message: sprintf('Logo item #%d has an image URL without a partner name / alt text.', (int) $idx + 1),
                    blockId: $block->id,
                );
            }
        }
    }

    /**
     * @param list<AuditIssue>   $issues
     * @param array<string, int> $seenAbKeys
     */
    private function auditAbTest(BlockInstance $block, array &$issues, array &$seenAbKeys): void
    {
        $rawValue = array_key_exists('experimentKey', $block->data) ? $block->data['experimentKey'] : 'hero_test';
        $rawKey = (is_string($rawValue) || is_int($rawValue) || (is_float($rawValue) && is_finite($rawValue)))
            ? trim((string) $rawValue)
            : 'hero_test';
        $experimentKey = VariantAssigner::sanitizeKey($rawKey !== '' ? $rawKey : 'exp_' . $block->id);

        if (isset($seenAbKeys[$experimentKey])) {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_WARNING,
                code: self::CODE_DUPLICATE_AB_KEY,
                message: sprintf('Duplicate A/B experiment key "%s" detected on this page.', $experimentKey),
                blockId: $block->id,
            );

            return;
        }

        $seenAbKeys[$experimentKey] = 1;
    }

    private static function scalarString(mixed $value): string
    {
        if (is_string($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return trim((string) $value);
        }

        return '';
    }
}
