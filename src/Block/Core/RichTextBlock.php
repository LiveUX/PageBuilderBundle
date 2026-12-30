<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;

#[AsPageBlock(
    type: 'core.rich_text',
    label: 'Rich Text / SEO Block',
    group: 'Content',
    description: 'Sanitized editorial or SEO text block.',
    icon: 'file-text',
    priority: 70,
)]
final class RichTextBlock extends AbstractPageBlock
{
    public function __construct(
        private readonly ContentSanitizer $sanitizer,
    ) {
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Heading', 'About Our Solutions')
            ->addRichText('content', 'Content', '<p>Write your corporate or SEO introduction here.</p>');
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $safe = $this->sanitizer->sanitizeRichHtml(is_string($data['content'] ?? null) ? $data['content'] : '');
        $data['content'] = $safe;
        $data['safeContent'] = $safe;

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        $title = is_string($resolvedData['title'] ?? null) ? trim($resolvedData['title']) : '';
        $content = is_string($resolvedData['content'] ?? null) ? trim($resolvedData['content']) : '';

        return $title !== '' || $content !== '';
    }
}
