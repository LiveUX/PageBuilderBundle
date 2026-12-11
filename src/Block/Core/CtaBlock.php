<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

#[AsPageBlock(
    type: 'core.cta',
    label: 'Call to Action Strip',
    group: 'Conversion',
    description: 'Action banner with heading, subtitle, and primary button.',
    icon: 'mouse-pointer-click',
    priority: 80,
)]
final class CtaBlock extends AbstractPageBlock
{
    public function __construct(
        private readonly LinkValidator $linkValidator = new LinkValidator(),
    ) {
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Heading', 'Ready to get started?', true)
            ->addTextarea('subtitle', 'Description', 'Contact our team for tailored pricing and fast turnaround.')
            ->addText('buttonLabel', 'Button Label', 'Request Quote')
            ->addLink('buttonUrl', 'Button Link', '/contact');
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['buttonUrl'] = $this->linkValidator->sanitize(is_string($data['buttonUrl'] ?? null) ? $data['buttonUrl'] : null);

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        $title = is_string($resolvedData['title'] ?? null) ? trim($resolvedData['title']) : '';
        $subtitle = is_string($resolvedData['subtitle'] ?? null) ? trim($resolvedData['subtitle']) : '';
        $buttonLabel = is_string($resolvedData['buttonLabel'] ?? null) ? trim($resolvedData['buttonLabel']) : '';
        $buttonUrl = is_string($resolvedData['buttonUrl'] ?? null) ? trim($resolvedData['buttonUrl']) : '';

        return $title !== '' || $subtitle !== '' || ($buttonLabel !== '' && $buttonUrl !== '');
    }
}
