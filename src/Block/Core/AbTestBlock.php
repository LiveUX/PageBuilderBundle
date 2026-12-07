<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;

/**
 * Domain-agnostic A/B experiment slot container.
 * In Studio, both Variant A and Variant B slots are editable side-by-side.
 * On the storefront, each visitor gets a sticky cookie assignment and only the winning variant renders.
 */
#[AsPageBlock(
    type: 'core.ab_test',
    label: 'A/B Test Experiment',
    group: 'Interactive',
    description: 'Splits storefront visitors across sticky Variant A and Variant B slots with click attribution.',
    icon: 'flask-conical',
    priority: 66,
    allowInSlots: false,
)]
final class AbTestBlock extends AbstractPageBlock implements SlotContainerInterface
{
    public function __construct(
        private readonly ?VariantAssigner $assigner = null,
    ) {
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('experimentKey', 'Experiment Key', 'hero_test')
            ->addNumber('splitPercent', 'Variant B Traffic (%)', 50, 0, 100)
            ->addSelect('forceVariant', 'Traffic Mode', [
                'Automatic Split (Sticky Cookie)' => 'auto',
                'Force Variant A (100%)' => 'a',
                'Force Variant B (100%)' => 'b',
            ], 'auto');
    }

    public function getSlotDefinitions(BlockInstance $block): array
    {
        return [
            'a' => 'Variant A (Control)',
            'b' => 'Variant B (Challenger)',
        ];
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $rawKey = is_scalar($data['experimentKey'] ?? null) ? trim((string) $data['experimentKey']) : '';
        $experimentKey = VariantAssigner::sanitizeKey($rawKey !== '' ? $rawKey : 'exp_' . $context->block->id);
        $splitPercent = is_numeric($data['splitPercent'] ?? null) ? max(0, min(100, (int) $data['splitPercent'])) : 50;
        $force = is_scalar($data['forceVariant'] ?? null) ? (string) $data['forceVariant'] : 'auto';
        if (!in_array($force, ['auto', 'a', 'b'], true)) {
            $force = 'auto';
        }

        if ($context->isEditor) {
            return [
                'experimentKey' => $experimentKey,
                'splitPercent' => $splitPercent,
                'forceVariant' => $force,
                'activeVariant' => 'both',
            ];
        }

        $activeVariant = $force !== 'auto'
            ? $force
            : ($this->assigner !== null ? $this->assigner->assign($experimentKey, $splitPercent) : 'a');

        return [
            'experimentKey' => $experimentKey,
            'splitPercent' => $splitPercent,
            'forceVariant' => $force,
            'activeVariant' => $activeVariant,
            '_active_slots' => [$activeVariant],
        ];
    }
}
