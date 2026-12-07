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

#[AsPageBlock(
    type: 'core.testimonials',
    label: 'Testimonials',
    group: 'Trust & Social Proof',
    description: 'Customer quote cards with star rating, avatar, name, and role.',
    icon: 'quote',
    priority: 74,
    allowInSlots: false,
)]
final class TestimonialsBlock extends AbstractPageBlock
{
    private const int MAX_ITEMS = 12;

    private readonly ImageUrlResolverInterface $imageUrlResolver;

    public function __construct(?ImageUrlResolverInterface $imageUrlResolver = null)
    {
        $this->imageUrlResolver = $imageUrlResolver ?? new PassThroughImageResolver();
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Heading', 'What Our Customers Say')
            ->addSelect('columns', 'Columns', ['2 Columns' => '2', '3 Columns' => '3'], '3', 'style')
            ->addRepeater('items', 'Testimonials', [
                new FieldDefinition('quote', FieldType::TEXTAREA, 'Quote'),
                new FieldDefinition('author', FieldType::TEXT, 'Name'),
                new FieldDefinition('role', FieldType::TEXT, 'Role / Company'),
                new FieldDefinition('avatar', FieldType::MEDIA, 'Avatar (optional)'),
                new FieldDefinition('rating', FieldType::SELECT, 'Rating', '5', false, 'content', '', [
                    'choices' => ['★★★★★' => '5', '★★★★☆' => '4', '★★★☆☆' => '3', 'No rating' => '0'],
                ]),
            ], [
                ['quote' => 'Fantastic quality and lightning-fast delivery.', 'author' => 'Alex Morgan', 'role' => 'Marketing Lead', 'avatar' => '', 'rating' => '5'],
                ['quote' => 'Support answered within minutes. Highly recommended!', 'author' => 'Sam Lee', 'role' => 'Store Owner', 'avatar' => '', 'rating' => '5'],
            ]);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['columns'] = ($data['columns'] ?? '3') === '2' ? '2' : '3';
        $data['items'] = $this->normalizeItems($data['items'] ?? []);

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return is_array($resolvedData['items'] ?? null) && $resolvedData['items'] !== [];
    }

    /**
     * @return list<array{quote: string, author: string, role: string, avatarUrl: ?string, rating: int}>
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
            $quote = is_string($item['quote'] ?? null) ? trim($item['quote']) : '';
            if ($quote === '') {
                continue;
            }
            $avatar = is_string($item['avatar'] ?? null) ? trim($item['avatar']) : '';
            $items[] = [
                'quote' => $quote,
                'author' => is_string($item['author'] ?? null) ? trim($item['author']) : '',
                'role' => is_string($item['role'] ?? null) ? trim($item['role']) : '',
                'avatarUrl' => $avatar !== '' ? $this->imageUrlResolver->resolve($avatar, 'avatar') : null,
                'rating' => max(0, min(5, (int) ($item['rating'] ?? 0))),
            ];
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $items;
    }
}
