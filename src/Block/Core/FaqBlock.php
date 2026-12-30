<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use Symfony\Contracts\Service\ResetInterface;

#[AsPageBlock(
    type: 'core.faq',
    label: 'FAQ Accordion',
    group: 'Content',
    description: 'Zero-JS accessible question & answer accordion with optional schema.org FAQPage structured data.',
    icon: 'circle-help',
    priority: 72,
)]
final class FaqBlock extends AbstractPageBlock implements ResetInterface
{
    private const int MAX_ITEMS = 40;

    /**
     * Search engines expect at most one FAQPage object per page; tracked per PageKey
     * so rendering multiple PageKeys in one request never suppresses FAQ schema on other pages.
     *
     * @var array<string, true>
     */
    private array $schemaEmittedPages = [];

    public function reset(): void
    {
        $this->schemaEmittedPages = [];
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Heading', 'Frequently Asked Questions')
            ->addTextarea('intro', 'Intro Text', '')
            ->addToggle('openFirst', 'Open First Item by Default', true, 'style')
            ->addToggle('emitSchema', 'Output FAQPage Structured Data (schema.org)', true, 'style')
            ->addRepeater('items', 'Questions', [
                new FieldDefinition('question', FieldType::TEXT, 'Question'),
                new FieldDefinition('answer', FieldType::TEXTAREA, 'Answer'),
            ], [
                ['question' => 'How long does delivery take?', 'answer' => 'Orders usually ship within 2–3 business days.'],
                ['question' => 'Can I return a product?', 'answer' => 'Yes, unused items can be returned within 14 days.'],
            ]);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['items'] = $this->normalizeItems($data['items'] ?? []);
        $data['jsonLd'] = null;

        $wantsSchema = ($data['emitSchema'] ?? true) !== false && !$context->isEditor;
        $pageId = $context->pageKey->toString();
        if ($wantsSchema && !isset($this->schemaEmittedPages[$pageId])) {
            $data['jsonLd'] = $this->buildJsonLd($data['items']);
            if ($data['jsonLd'] !== null) {
                if (count($this->schemaEmittedPages) >= 128) {
                    array_shift($this->schemaEmittedPages);
                }
                $this->schemaEmittedPages[$pageId] = true;
            }
        }

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return is_array($resolvedData['items'] ?? null) && $resolvedData['items'] !== [];
    }

    /**
     * @return list<array{question: string, answer: string}>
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
            $rawQ = is_string($item['question'] ?? null) ? $item['question'] : '';
            $rawA = is_string($item['answer'] ?? null) ? $item['answer'] : '';
            $question = trim((string) preg_replace('/[\t\r\n]+/', ' ', (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $rawQ)));
            $answer = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', str_replace(["\r\n", "\r"], "\n", $rawA)));
            if ($question === '' || $answer === '') {
                continue;
            }
            $items[] = ['question' => $question, 'answer' => $answer];
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $items;
    }

    /**
     * Builds a script-safe FAQPage JSON-LD payload (</script> breakout impossible via JSON_HEX_TAG).
     *
     * @param list<array{question: string, answer: string}> $items
     */
    private function buildJsonLd(array $items): ?string
    {
        if ($items === []) {
            return null;
        }

        $entities = array_map(static fn (array $item): array => [
            '@type' => 'Question',
            'name' => $item['question'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['answer']],
        ], $items);

        $json = json_encode(
            ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return is_string($json) ? $json : null;
    }
}
