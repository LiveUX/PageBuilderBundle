<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

#[AsPageBlock(
    type: 'core.feature_grid',
    label: 'Feature / Trust Grid',
    group: 'Trust & Social Proof',
    description: 'Icon + title + text grid for benefits, services, or a trust strip (free shipping, secure payment, easy returns).',
    icon: 'layout-grid',
    priority: 78,
)]
final class FeatureGridBlock extends AbstractPageBlock
{
    private const int MAX_ITEMS = 12;

    public function __construct(
        private readonly LinkValidator $linkValidator = new LinkValidator(),
    ) {
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Heading', '')
            ->addText('subtitle', 'Subtitle', '')
            ->addSelect('columns', 'Columns', ['2 Columns' => '2', '3 Columns' => '3', '4 Columns' => '4'], '4', 'style')
            ->addSelect('variant', 'Style', ['Cards' => 'cards', 'Minimal Strip' => 'minimal'], 'cards', 'style')
            ->addRepeater('items', 'Items', [
                new FieldDefinition('icon', FieldType::TEXT, 'Icon (emoji or short text)'),
                new FieldDefinition('title', FieldType::TEXT, 'Title'),
                new FieldDefinition('text', FieldType::TEXTAREA, 'Description'),
                new FieldDefinition('url', FieldType::LINK, 'Link (optional)'),
            ], [
                ['icon' => '🚚', 'title' => 'Fast Delivery', 'text' => 'Ships within 2 business days.', 'url' => ''],
                ['icon' => '🔒', 'title' => 'Secure Payment', 'text' => '256-bit SSL encrypted checkout.', 'url' => ''],
                ['icon' => '↩️', 'title' => 'Easy Returns', 'text' => '14-day hassle-free returns.', 'url' => ''],
                ['icon' => '💬', 'title' => 'Live Support', 'text' => 'Real people, every weekday.', 'url' => ''],
            ]);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['columns'] = in_array($data['columns'] ?? null, ['2', '3', '4'], true) ? $data['columns'] : '4';
        $data['variant'] = ($data['variant'] ?? 'cards') === 'minimal' ? 'minimal' : 'cards';
        $data['items'] = $this->normalizeItems($data['items'] ?? []);

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return is_array($resolvedData['items'] ?? null) && $resolvedData['items'] !== [];
    }

    /**
     * @return list<array{icon: string, title: string, text: string, url: string}>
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
            $title = is_string($item['title'] ?? null) ? trim($item['title']) : '';
            if ($title === '') {
                continue;
            }
            $items[] = [
                'icon' => mb_substr(is_string($item['icon'] ?? null) ? trim($item['icon']) : '', 0, 8),
                'title' => $title,
                'text' => is_string($item['text'] ?? null) ? trim($item['text']) : '',
                'url' => $this->linkValidator->sanitize(is_string($item['url'] ?? null) ? $item['url'] : null),
            ];
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $items;
    }
}
