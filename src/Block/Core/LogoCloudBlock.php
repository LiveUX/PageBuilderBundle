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
    type: 'core.logo_cloud',
    label: 'Logo Cloud',
    group: 'Trust & Social Proof',
    description: 'Partner, client, or press logos with optional links and grayscale-to-color hover.',
    icon: 'award',
    priority: 66,
    allowInSlots: false,
)]
final class LogoCloudBlock extends AbstractPageBlock
{
    private const int MAX_ITEMS = 24;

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
            ->addText('title', 'Heading', 'Trusted by leading brands')
            ->addToggle('grayscale', 'Grayscale Until Hover', true, 'style')
            ->addRepeater('items', 'Logos', [
                new FieldDefinition('image', FieldType::MEDIA, 'Logo Image'),
                new FieldDefinition('name', FieldType::TEXT, 'Brand Name (alt text)'),
                new FieldDefinition('url', FieldType::LINK, 'Link (optional)'),
            ]);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['items'] = $this->normalizeItems($data['items'] ?? []);

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return is_array($resolvedData['items'] ?? null) && $resolvedData['items'] !== [];
    }

    /**
     * @return list<array{imageUrl: ?string, name: string, url: string}>
     */
    private function normalizeItems(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $items = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $image = is_string($item['image'] ?? null) ? trim($item['image']) : '';
            $imageUrl = $image !== '' ? $this->imageUrlResolver->resolve($image, 'logo') : null;
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            if ($imageUrl === null && $name === '') {
                continue;
            }
            $items[] = [
                'imageUrl' => $imageUrl,
                'name' => $name,
                'url' => $this->linkValidator->sanitize(is_string($item['url'] ?? null) ? $item['url'] : null),
            ];
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $items;
    }
}
