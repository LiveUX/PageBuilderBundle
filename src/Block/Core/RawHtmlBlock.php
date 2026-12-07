<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;

#[AsPageBlock(
    type: 'core.raw_html',
    label: 'Custom HTML / Safe Embed',
    group: 'Content',
    description: 'Permission-guarded HTML or allowlisted embed block (sandboxed in editor).',
    icon: 'code',
    priority: 40,
)]
final class RawHtmlBlock extends AbstractPageBlock
{
    public function __construct(
        private readonly ContentSanitizer $sanitizer,
        private readonly bool $allowRawHtml = false,
    ) {
    }

    public function getSchema(): BlockSchema
    {
        $modes = [
            'Sanitized HTML' => 'sanitized',
        ];
        if ($this->allowRawHtml) {
            $modes['Trusted Raw HTML (Super Admin)'] = 'raw';
        }

        return BlockSchema::create()
            ->addText('title', 'Internal Label', 'Custom Embed')
            ->addSelect('mode', 'Rendering Mode', $modes, 'sanitized')
            ->addCode('code', 'HTML / Embed Code', '');
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $raw = is_string($data['code'] ?? null) ? $data['code'] : '';
        $mode = is_string($data['mode'] ?? null) ? $data['mode'] : 'sanitized';

        $isTrustedRaw = $this->allowRawHtml && $mode === 'raw';
        $data['mode'] = $isTrustedRaw ? 'raw' : 'sanitized';
        $data['safeHtml'] = $isTrustedRaw ? $raw : $this->sanitizer->sanitizeRichHtml($raw);

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return is_string($resolvedData['safeHtml'] ?? null) && trim($resolvedData['safeHtml']) !== '';
    }
}
