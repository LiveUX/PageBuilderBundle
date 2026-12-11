<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

#[AsPageBlock(
    type: 'core.hero_slider',
    label: 'Hero Slider',
    group: 'Hero & Banners',
    description: 'Responsive full-width slider with mobile image and LCP optimization.',
    icon: 'images',
    priority: 100,
    allowInSlots: false,
)]
final class HeroSliderBlock extends AbstractPageBlock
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
            ->addSelect('aspectRatio', 'Aspect Ratio', [
                '5/2 (1500x600)' => '5/2',
                '16/9 (Widescreen)' => '16/9',
                '21/9 (Cinematic)' => '21/9',
            ], '5/2', 'style')
            ->addSelect('transition', 'Transition', [
                'Fade' => 'fade',
                'Slide' => 'slide',
            ], 'fade', 'style')
            ->addToggle('autoplay', 'Autoplay', true, 'style')
            ->addNumber('intervalMs', 'Autoplay Interval (ms)', 5000, 2000, 15000)
            ->addRepeater('slides', 'Slides', [
                new FieldDefinition('desktopImage', FieldType::MEDIA, 'Desktop Image'),
                new FieldDefinition('mobileImage', FieldType::MEDIA, 'Mobile Image (Optional)'),
                new FieldDefinition('badge', FieldType::TEXT, 'Badge'),
                new FieldDefinition('title', FieldType::TEXT, 'Heading'),
                new FieldDefinition('subtitle', FieldType::TEXTAREA, 'Subtitle'),
                new FieldDefinition('ctaLabel', FieldType::TEXT, 'Button Label'),
                new FieldDefinition('ctaUrl', FieldType::LINK, 'Link URL'),
                new FieldDefinition('alt', FieldType::TEXT, 'Image Alt Text'),
                new FieldDefinition('active', FieldType::TOGGLE, 'Active', true),
            ], [
                [
                    'desktopImage' => '',
                    'mobileImage' => '',
                    'badge' => 'Featured',
                    'title' => 'Welcome to Your Storefront',
                    'subtitle' => 'Customize every section visually with zero lock-in.',
                    'ctaLabel' => 'Explore Now',
                    'ctaUrl' => '/',
                    'alt' => 'Featured banner',
                    'active' => true,
                ],
            ]);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $ar = (string) ($data['aspectRatio'] ?? '5/2');
        $data['aspectRatio'] = in_array($ar, ['5/2', '16/9', '21/9'], true) ? $ar : '5/2';
        $transition = (string) ($data['transition'] ?? 'fade');
        $data['transition'] = in_array($transition, ['fade', 'slide'], true) ? $transition : 'fade';
        $data['intervalMs'] = max(2000, min(15000, (int) ($data['intervalMs'] ?? 5000)));

        $data['slides'] = $this->normalizeSlides($data['slides'] ?? null, $context->isEditor);

        return $data;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeSlides(mixed $rawSlides, bool $isEditor): array
    {
        if (!is_array($rawSlides)) {
            return [];
        }

        $sanitizedSlides = [];
        foreach (array_slice($rawSlides, 0, 20) as $slide) {
            if (!is_array($slide)) {
                continue;
            }
            $desktopRaw = is_scalar($slide['desktopImage'] ?? null) ? trim((string) $slide['desktopImage']) : '';
            $mobileRaw = is_scalar($slide['mobileImage'] ?? null) ? trim((string) $slide['mobileImage']) : '';
            $entry = [
                'desktopImage' => $desktopRaw,
                'mobileImage' => $mobileRaw,
                'desktopUrl' => $desktopRaw !== '' ? $this->imageUrlResolver->resolve($desktopRaw, 'hero') : null,
                'mobileUrl' => $mobileRaw !== '' ? $this->imageUrlResolver->resolve($mobileRaw, 'hero') : null,
                'badge' => is_scalar($slide['badge'] ?? null) ? trim((string) $slide['badge']) : '',
                'title' => is_scalar($slide['title'] ?? null) ? trim((string) $slide['title']) : '',
                'subtitle' => is_scalar($slide['subtitle'] ?? null) ? trim((string) $slide['subtitle']) : '',
                'ctaLabel' => is_scalar($slide['ctaLabel'] ?? null) ? trim((string) $slide['ctaLabel']) : '',
                'ctaUrl' => $this->linkValidator->sanitize(is_string($slide['ctaUrl'] ?? null) ? $slide['ctaUrl'] : null),
                'alt' => is_scalar($slide['alt'] ?? null) ? trim((string) $slide['alt']) : '',
                'active' => filter_var($slide['active'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true,
            ];
            if (!$isEditor && !$this->slideHasContent($entry)) {
                continue;
            }
            $sanitizedSlides[] = $entry;
        }

        return $sanitizedSlides;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        if (!is_array($resolvedData['slides'] ?? null)) {
            return false;
        }

        foreach ($resolvedData['slides'] as $slide) {
            if (!is_array($slide) || (($slide['active'] ?? true) === false)) {
                continue;
            }
            if ($context->isEditor || $this->slideHasContent($slide)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $slide
     */
    private function slideHasContent(array $slide): bool
    {
        return (is_string($slide['desktopUrl'] ?? null) && $slide['desktopUrl'] !== '')
            || (is_string($slide['mobileUrl'] ?? null) && $slide['mobileUrl'] !== '')
            || ($slide['title'] ?? '') !== ''
            || ($slide['subtitle'] ?? '') !== ''
            || (($slide['ctaLabel'] ?? '') !== '' && ($slide['ctaUrl'] ?? '') !== '');
    }
}
