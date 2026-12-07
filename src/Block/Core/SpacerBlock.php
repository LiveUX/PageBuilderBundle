<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;

#[AsPageBlock(
    type: 'core.spacer',
    label: 'Spacer / Divider',
    group: 'Layout',
    description: 'Vertical breathing room between sections with an optional divider line.',
    icon: 'separator-horizontal',
    priority: 30,
)]
final class SpacerBlock extends AbstractPageBlock
{
    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addSelect('size', 'Height', [
                'Small (16px)' => 'sm',
                'Medium (32px)' => 'md',
                'Large (56px)' => 'lg',
                'Extra Large (88px)' => 'xl',
            ], 'md', 'style')
            ->addToggle('divider', 'Show Divider Line', false, 'style');
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['size'] = in_array($data['size'] ?? null, ['sm', 'md', 'lg', 'xl'], true) ? $data['size'] : 'md';
        $data['divider'] = ($data['divider'] ?? false) === true;

        return $data;
    }
}
