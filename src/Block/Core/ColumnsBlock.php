<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;

#[AsPageBlock(
    type: 'core.columns',
    label: 'Columns Container (Slots)',
    group: 'Layout',
    description: 'Responsive 2-column or 3-column container supporting nested slot blocks (max depth 2).',
    icon: 'columns-2',
    priority: 85,
    allowInSlots: false,
)]
final class ColumnsBlock extends AbstractPageBlock implements SlotContainerInterface
{
    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Optional Section Title', '')
            ->addSelect('ratio', 'Column Layout', [
                '50 / 50 (2 Columns)' => '50-50',
                '60 / 40 (Wide Left)' => '60-40',
                '40 / 60 (Wide Right)' => '40-60',
                '33 / 33 / 33 (3 Columns)' => '33-33-33',
            ], '50-50', 'style');
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $ratio = (string) ($data['ratio'] ?? '50-50');
        $data['ratio'] = in_array($ratio, ['50-50', '60-40', '40-60', '33-33-33'], true) ? $ratio : '50-50';

        return $data;
    }

    public function getSlotDefinitions(BlockInstance $block): array
    {
        $ratio = is_string($block->data['ratio'] ?? null) ? $block->data['ratio'] : '50-50';
        if ($ratio === '33-33-33') {
            return [
                'left' => 'Column 1 (Left)',
                'right' => 'Column 2 (Middle)',
                'third' => 'Column 3 (Right)',
            ];
        }

        return [
            'left' => 'Column 1 (Left)',
            'right' => 'Column 2 (Right)',
        ];
    }
}
