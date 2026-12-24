<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Auditor\Rule;

use DateTimeImmutable;
use LiveUX\PageBuilderBundle\Attribute\AsPageAuditRule;
use LiveUX\PageBuilderBundle\Contract\AutoFixableAuditRuleInterface;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;

#[AsPageAuditRule(priority: 50)]
final class ScheduleAndVisibilityAuditRule implements AutoFixableAuditRuleInterface
{
    public const string CODE_EMPTY_PAGE = 'page.all_blocks_hidden';
    public const string CODE_SCHEDULE_INVERTED = 'block.schedule_inverted';
    public const string CODE_SCHEDULE_EXPIRED = 'block.schedule_expired';
    public const string CODE_SCHEDULE_INVALID = 'block.schedule_invalid';
    public const string CODE_GHOST_DEVICE = 'block.ghost_device';

    private readonly LocalDateTimeParser $dates;

    public function __construct(
        ?LocalDateTimeParser $dates = null,
        private readonly ?BlockRegistry $blockRegistry = null,
    ) {
        $this->dates = $dates ?? new LocalDateTimeParser();
    }

    public function audit(PageKey $pageKey, array $blocks): array
    {
        $issues = [];
        if ($blocks !== [] && array_filter($blocks, static fn (BlockInstance $b): bool => $b->active) === []) {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_ERROR,
                code: self::CODE_EMPTY_PAGE,
                message: 'All blocks on this page are hidden; publishing will render an empty page.',
            );
        }

        $now = $this->dates->now();
        foreach ($blocks as $block) {
            $this->inspectBlockTree($block, $now, $issues);
        }

        return $issues;
    }

    public function supportsFix(string $issueCode): bool
    {
        return in_array($issueCode, [
            self::CODE_SCHEDULE_INVERTED,
            self::CODE_SCHEDULE_EXPIRED,
            self::CODE_SCHEDULE_INVALID,
            self::CODE_GHOST_DEVICE,
        ], true);
    }

    public function fix(PageKey $pageKey, array $blocks, string $issueCode, ?string $blockId = null): array
    {
        return array_map(fn (BlockInstance $block): BlockInstance => $this->fixBlockTree($block, $issueCode, $blockId), $blocks);
    }

    private function fixBlockTree(BlockInstance $block, string $issueCode, ?string $blockId, int $depth = 0): BlockInstance
    {
        $updatedSlots = [];
        if ($depth < 6) {
            $definedSlots = $this->resolveDefinedSlots($block);
            foreach ($block->slots as $slotName => $children) {
                if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                    $updatedSlots[$slotName] = $children;
                    continue;
                }
                $updatedSlots[$slotName] = array_map(
                    fn (BlockInstance $child): BlockInstance => $this->fixBlockTree($child, $issueCode, $blockId, $depth + 1),
                    $children,
                );
            }
        } else {
            $updatedSlots = $block->slots;
        }

        $current = new BlockInstance(
            $block->id,
            $block->type,
            $block->schemaVersion,
            $block->active,
            $block->data,
            $updatedSlots,
            $block->style,
            $block->visibility,
            $block->schedule,
            $block->locked,
            $block->globalRef,
            $block->note,
        );

        if ($blockId !== null && $blockId !== '' && $current->id !== $blockId) {
            return $current;
        }

        return $this->applyFixToBlock($current, $issueCode);
    }

    private function applyFixToBlock(BlockInstance $block, string $issueCode): BlockInstance
    {
        $startParsed = $this->tryParseDate($block->schedule['startAt'] ?? null, false);
        $endParsed = $this->tryParseDate($block->schedule['endAt'] ?? null, true);

        if ($issueCode === self::CODE_SCHEDULE_EXPIRED) {
            if ($block->active && $endParsed instanceof DateTimeImmutable && $endParsed < $this->dates->now()) {
                return $block->withActive(false);
            }

            return $block;
        }

        if ($issueCode === self::CODE_SCHEDULE_INVERTED) {
            if ($startParsed instanceof DateTimeImmutable && $endParsed instanceof DateTimeImmutable && $endParsed < $startParsed) {
                $schedule = $block->schedule;
                $schedule['endAt'] = null;

                return $this->cloneWithMeta($block, $block->visibility, $schedule);
            }

            return $block;
        }

        if ($issueCode === self::CODE_SCHEDULE_INVALID) {
            if ($startParsed === false || $endParsed === false) {
                $schedule = $block->schedule;
                if ($startParsed === false) {
                    $schedule['startAt'] = null;
                }
                if ($endParsed === false) {
                    $schedule['endAt'] = null;
                }

                return $this->cloneWithMeta($block, $block->visibility, $schedule);
            }

            return $block;
        }

        if ($issueCode === self::CODE_GHOST_DEVICE) {
            if ($block->active && ($block->visibility['desktop'] ?? true) === false && ($block->visibility['mobile'] ?? true) === false) {
                $visibility = $block->visibility;
                $visibility['desktop'] = true;
                $visibility['mobile'] = true;

                return $this->cloneWithMeta($block, $visibility, $block->schedule);
            }

            return $block;
        }

        return $block;
    }

    /**
     * @param array<string, mixed>   $visibility
     * @param array<string, ?string> $schedule
     */
    private function cloneWithMeta(BlockInstance $block, array $visibility, array $schedule): BlockInstance
    {
        return new BlockInstance(
            $block->id,
            $block->type,
            $block->schemaVersion,
            $block->active,
            $block->data,
            $block->slots,
            $block->style,
            $visibility,
            $schedule,
            $block->locked,
            $block->globalRef,
            $block->note,
        );
    }

    /**
     * @param list<AuditIssue> $issues
     */
    private function inspectBlockTree(BlockInstance $block, DateTimeImmutable $now, array &$issues, int $depth = 0): void
    {
        if ($depth > 6) {
            return;
        }
        $this->inspectBlock($block, $now, $issues);
        $definedSlots = $this->resolveDefinedSlots($block);
        foreach ($block->slots as $slotName => $children) {
            if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                continue;
            }
            foreach ($children as $child) {
                $this->inspectBlockTree($child, $now, $issues, $depth + 1);
            }
        }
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
        $effectiveBlock = $block;
        if ($handler instanceof BlockUpgraderInterface) {
            $meta = $this->blockRegistry->getMetadata($block->type);
            if ($meta !== null && $block->schemaVersion < $meta->schemaVersion) {
                $effectiveBlock = $block->withUpgradedData($handler->upgrade($block->data, $block->schemaVersion), $meta->schemaVersion);
            }
        }

        return array_keys($handler->getSlotDefinitions($effectiveBlock));
    }

    /**
     * @param list<AuditIssue> $issues
     */
    private function inspectBlock(BlockInstance $block, DateTimeImmutable $now, array &$issues): void
    {
        $startRaw = $block->schedule['startAt'] ?? null;
        $endRaw = $block->schedule['endAt'] ?? null;

        $startParsed = $this->tryParseDate($startRaw, false);
        $endParsed = $this->tryParseDate($endRaw, true);

        if ($startParsed === false || $endParsed === false) {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_ERROR,
                code: self::CODE_SCHEDULE_INVALID,
                message: sprintf('Block "%s" has an invalid schedule date format.', $block->type),
                blockId: $block->id,
                autoFixable: true,
                fixLabel: 'Reset invalid schedule',
            );
        } else {
            if ($startParsed !== null && $endParsed !== null && $endParsed < $startParsed) {
                $issues[] = new AuditIssue(
                    severity: AuditIssue::SEVERITY_ERROR,
                    code: self::CODE_SCHEDULE_INVERTED,
                    message: sprintf('Block "%s" has an end date earlier than its start date.', $block->type),
                    blockId: $block->id,
                    autoFixable: true,
                    fixLabel: 'Clear end date',
                );
            } elseif ($endParsed !== null && $endParsed < $now && $block->active) {
                $issues[] = new AuditIssue(
                    severity: AuditIssue::SEVERITY_WARNING,
                    code: self::CODE_SCHEDULE_EXPIRED,
                    message: sprintf('Block "%s" expired on %s but is still active on canvas.', $block->type, $endParsed->format('Y-m-d')),
                    blockId: $block->id,
                    autoFixable: true,
                    fixLabel: 'Hide expired block',
                );
            }
        }

        $desktop = $block->visibility['desktop'] ?? true;
        $mobile = $block->visibility['mobile'] ?? true;
        if ($block->active && $desktop === false && $mobile === false) {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_WARNING,
                code: self::CODE_GHOST_DEVICE,
                message: sprintf('Block "%s" is hidden on both Desktop and Mobile.', $block->type),
                blockId: $block->id,
                autoFixable: true,
                fixLabel: 'Enable all devices',
            );
        }
    }

    /**
     * Returns null when empty, DateTimeImmutable when valid, or false when malformed.
     */
    private function tryParseDate(mixed $raw, bool $endOfDayIfDateOnly): DateTimeImmutable|false|null
    {
        return $this->dates->parse($raw, $endOfDayIfDateOnly);
    }
}
