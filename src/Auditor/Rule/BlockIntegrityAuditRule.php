<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Auditor\Rule;

use LiveUX\PageBuilderBundle\Attribute\AsPageAuditRule;
use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\PageAuditRuleInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use Symfony\Contracts\Service\ResetInterface;

#[AsPageAuditRule(priority: 40)]
final class BlockIntegrityAuditRule implements PageAuditRuleInterface, ResetInterface
{
    public const string CODE_UNKNOWN_BLOCK = 'block.unknown_type';
    public const string CODE_UNSAFE_LINK = 'block.unsafe_link';
    public const string CODE_UNSAFE_MEDIA = 'block.unsafe_media';

    private readonly ImageUrlResolverInterface $imageUrlResolver;

    /** @var array<string, list<FieldDefinition>> */
    private array $schemaFieldsCache = [];

    public function __construct(
        private readonly BlockRegistry $blockRegistry,
        private readonly LinkValidator $linkValidator,
        ?ImageUrlResolverInterface $imageUrlResolver = null,
    ) {
        $this->imageUrlResolver = $imageUrlResolver ?? new PassThroughImageResolver();
    }

    public function reset(): void
    {
        $this->schemaFieldsCache = [];
    }

    public function audit(PageKey $pageKey, array $blocks): array
    {
        $issues = [];
        foreach ($blocks as $block) {
            $this->inspectBlock($block, $issues);
        }

        return $issues;
    }

    /**
     * @param list<AuditIssue> $issues
     */
    private function inspectBlock(BlockInstance $block, array &$issues, int $depth = 0): void
    {
        if ($depth > 6) {
            return;
        }
        if (!$this->blockRegistry->has($block->type)) {
            $issues[] = new AuditIssue(
                severity: AuditIssue::SEVERITY_WARNING,
                code: self::CODE_UNKNOWN_BLOCK,
                message: sprintf('Block type "%s" is not registered. Data is preserved safely.', $block->type),
                blockId: $block->id,
            );

            return;
        }

        $handler = $this->blockRegistry->get($block->type);
        $meta = $this->blockRegistry->getMetadata($block->type);
        $data = $block->data;
        $effectiveBlock = $block;
        if ($handler instanceof BlockUpgraderInterface && $meta !== null && $block->schemaVersion < $meta->schemaVersion) {
            $data = $handler->upgrade($data, $block->schemaVersion);
            $effectiveBlock = $block->withUpgradedData($data, $meta->schemaVersion);
        }

        $fields = $this->schemaFieldsCache[$block->type]
            ??= $handler->getSchema()->getFields();
        $this->inspectFields($effectiveBlock, $fields, $data, $issues, '', 0);

        $definedSlots = $handler instanceof SlotContainerInterface
            ? array_keys($handler->getSlotDefinitions($effectiveBlock))
            : null;
        foreach ($block->slots as $slotName => $children) {
            if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                continue;
            }
            foreach ($children as $child) {
                $this->inspectBlock($child, $issues, $depth + 1);
            }
        }
    }

    /**
     * @param list<FieldDefinition> $fields
     * @param array<string, mixed>  $data
     * @param list<AuditIssue>      $issues
     */
    private function inspectFields(BlockInstance $block, array $fields, array $data, array &$issues, string $prefix = '', int $depth = 0): void
    {
        if ($depth > 4) {
            return;
        }
        foreach ($fields as $field) {
            $value = $data[$field->name] ?? null;

            if ($field->type === FieldType::LINK) {
                if (is_string($value)) {
                    $candidate = $this->normalizeAuditedLinkValue($block->type, $field->name, $value);
                    if (!$this->linkValidator->isSafe($candidate)) {
                        $issues[] = new AuditIssue(
                            severity: AuditIssue::SEVERITY_ERROR,
                            code: self::CODE_UNSAFE_LINK,
                            message: sprintf('Block "%s" contains an unsafe URL in field "%s".', $block->type, $prefix . $field->name),
                            blockId: $block->id,
                        );
                    }
                }
                continue;
            }

            if ($field->type === FieldType::MEDIA) {
                if (is_string($value) && trim($value) !== '' && $this->imageUrlResolver->resolve($value) === null) {
                    $issues[] = new AuditIssue(
                        severity: AuditIssue::SEVERITY_ERROR,
                        code: self::CODE_UNSAFE_MEDIA,
                        message: sprintf('Block "%s" contains an unsafe or invalid media path in field "%s".', $block->type, $prefix . $field->name),
                        blockId: $block->id,
                    );
                }
                continue;
            }

            if ($field->type === FieldType::REPEATER && is_array($value)) {
                foreach ($value as $idx => $item) {
                    if (is_array($item)) {
                        $this->inspectFields($block, $field->children, $item, $issues, sprintf('%s[%d].', $prefix . $field->name, (int) $idx), $depth + 1);
                    }
                }
            }
        }
    }

    /**
     * Aligns core.video bare relative media paths (e.g. "uploads/promo.mp4") with VideoBlock::parseVideoUrl().
     */
    private function normalizeAuditedLinkValue(string $blockType, string $fieldName, string $value): string
    {
        $trimmed = trim($value);
        if (
            $blockType === 'core.video'
            && $fieldName === 'url'
            && $trimmed !== ''
            && !str_starts_with($trimmed, '/')
            && !str_contains($trimmed, ':')
            && !str_contains($trimmed, '..')
            && !str_contains($trimmed, '\\')
            && preg_match('/[\x00-\x1F\x7F<>"\'`]/', $trimmed) !== 1
        ) {
            return '/' . $trimmed;
        }

        return $value;
    }
}
