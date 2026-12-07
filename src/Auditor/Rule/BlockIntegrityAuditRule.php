<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Auditor\Rule;

use LiveUX\PageBuilderBundle\Attribute\AsPageAuditRule;
use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Contract\PageAuditRuleInterface;
use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

#[AsPageAuditRule(priority: 40)]
final class BlockIntegrityAuditRule implements PageAuditRuleInterface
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

        $fields = $this->schemaFieldsCache[$block->type]
            ??= $this->blockRegistry->get($block->type)->getSchema()->getFields();
        $this->inspectFields($block, $fields, $block->data, $issues, '', 0);

        foreach ($block->slots as $children) {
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
                if (is_string($value) && !$this->linkValidator->isSafe($value)) {
                    $issues[] = new AuditIssue(
                        severity: AuditIssue::SEVERITY_ERROR,
                        code: self::CODE_UNSAFE_LINK,
                        message: sprintf('Block "%s" contains an unsafe URL in field "%s".', $block->type, $prefix . $field->name),
                        blockId: $block->id,
                    );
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
}
