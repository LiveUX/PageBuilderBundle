<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

#[AsPageBlock(
    type: 'core.announcement',
    label: 'Announcement Bar',
    group: 'Hero & Banners',
    description: 'Slim top campaign or notice strip with optional link.',
    icon: 'megaphone',
    priority: 95,
)]
final class AnnouncementBlock extends AbstractPageBlock
{
    public function __construct(
        private readonly LinkValidator $linkValidator = new LinkValidator(),
    ) {
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Announcement Text', 'Free shipping on qualifying orders!', true)
            ->addLink('url', 'Link URL')
            ->addToggle('dismissible', 'Allow Dismiss', false);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['url'] = $this->linkValidator->sanitize(is_string($data['url'] ?? null) ? $data['url'] : null);

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return is_string($resolvedData['title'] ?? null) && trim($resolvedData['title']) !== '';
    }
}
