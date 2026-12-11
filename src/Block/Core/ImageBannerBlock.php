<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

#[AsPageBlock(
    type: 'core.image_banner',
    label: 'Image Banner',
    group: 'Hero & Banners',
    description: 'Single clickable responsive banner with optional mobile image and automatic LCP prioritization.',
    icon: 'image',
    priority: 98,
)]
final class ImageBannerBlock extends AbstractPageBlock
{
    private readonly ImageUrlResolverInterface $imageUrlResolver;

    public function __construct(
        private readonly LinkValidator $linkValidator = new LinkValidator(),
        ?ImageUrlResolverInterface $imageUrlResolver = null,
    ) {
        $this->imageUrlResolver = $imageUrlResolver ?? new PassThroughImageResolver();
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addMedia('desktopImage', 'Desktop Image')
            ->addMedia('mobileImage', 'Mobile Image (optional)')
            ->addText('alt', 'Alt Text (accessibility & SEO)', '')
            ->addLink('url', 'Link URL (optional)')
            ->addText('caption', 'Caption (optional)', '')
            ->addSelect('aspectRatio', 'Aspect Ratio', [
                'Original Image Ratio' => 'auto',
                '21 / 9 (Cinematic)' => '21-9',
                '16 / 9 (Widescreen)' => '16-9',
                '3 / 1 (Wide Strip)' => '3-1',
                '4 / 1 (Slim Strip)' => '4-1',
            ], 'auto', 'style')
            ->addToggle('rounded', 'Rounded Corners', true, 'style');
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['url'] = $this->linkValidator->sanitize(is_string($data['url'] ?? null) ? $data['url'] : null);
        $data['desktopUrl'] = $this->resolveImage($data['desktopImage'] ?? null);
        $data['mobileUrl'] = $this->resolveImage($data['mobileImage'] ?? null);
        $data['aspectRatio'] = in_array($data['aspectRatio'] ?? null, ['auto', '21-9', '16-9', '3-1', '4-1'], true) ? $data['aspectRatio'] : 'auto';

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return (is_string($resolvedData['desktopUrl'] ?? null) && $resolvedData['desktopUrl'] !== '')
            || (is_string($resolvedData['mobileUrl'] ?? null) && $resolvedData['mobileUrl'] !== '');
    }

    private function resolveImage(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        return $this->imageUrlResolver->resolve(trim($raw), 'banner');
    }
}
