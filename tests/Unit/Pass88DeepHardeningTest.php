<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Block\Core\RichTextBlock;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\PageAuditRuleInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;

final class Pass88DeepHardeningTest extends TestCase
{
    public function testRichTextTemplateFailsClosedWhenRenderedWithoutResolve(): void
    {
        $twig = new Environment(new FilesystemLoader([dirname(__DIR__, 2) . '/templates']));
        $block = new BlockInstance('rt1', 'core.rich_text', 1, true, [
            'title' => 'Hello',
            'content' => '<p>Safe</p><img src=x onerror=alert(1)>',
        ]);

        // Direct template render without RichTextBlock::resolve() must auto-escape data.content
        $directHtml = $twig->render('blocks/default/core/rich_text.html.twig', [
            'block' => $block,
            'data' => $block->data,
        ]);
        self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $directHtml);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $directHtml);

        // Normal render through RichTextBlock::resolve() emits sanitized HTML via safeContent
        $handler = new RichTextBlock(new ContentSanitizer());
        $resolvedData = $handler->resolve(new BlockContext($block, new PageKey('home')));
        $resolvedHtml = $twig->render('blocks/default/core/rich_text.html.twig', [
            'block' => $block,
            'data' => $resolvedData,
        ]);
        self::assertStringContainsString('<p>Safe</p>', $resolvedHtml);
        self::assertStringNotContainsString('onerror', $resolvedHtml);
    }

    public function testCacheInvalidatorNormalizesColonAndSlashTagsSymmetricallyWithPageRendererAndSkipsZeroTtl(): void
    {
        $renders = 0;
        $currentTtl = 600;
        $taggedBlock = new class($renders, $currentTtl) extends AbstractPageBlock implements CacheableBlockInterface {
            public function __construct(
                private int &$renders,
                private int &$ttl,
            ) {
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function isCacheable(BlockContext $context): bool
            {
                return true;
            }

            public function getCacheTtl(BlockContext $context): ?int
            {
                return $this->ttl;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return ['product:42', 'category/drinkware'];
            }

            public function getTemplate(BlockContext $context): ?string
            {
                ++$this->renders;

                return 'card.html.twig';
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator(['test.card' => static fn (): object => $taggedBlock]),
            ['test.card' => ['type' => 'test.card', 'label' => 'Card', 'group' => 'Core']],
        );
        $twig = new Environment(new ArrayLoader(['card.html.twig' => '<div>Card</div>']));
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, $pool);
        $invalidator = new PageBuilderCacheInvalidator($pool);

        $key = new PageKey('shop');
        $blocks = [new BlockInstance('c1', 'test.card')];

        $renderer->renderBlocks($key, $blocks);
        $renderer->renderBlocks($key, $blocks);
        self::assertSame(1, $renders);

        // Passing raw tag "product:42" (with colon) normalizes to "product_42" and invalidates the cached fragment!
        self::assertTrue($invalidator->invalidateTags(['product:42']));
        $renderer->renderBlocks($key, $blocks);
        self::assertSame(2, $renders);

        // Zero or negative TTL skips writing to cache pool completely
        self::assertTrue($invalidator->invalidateTags(['category/drinkware']));
        $currentTtl = 0;
        $renderer->renderBlocks($key, $blocks);
        $renderer->renderBlocks($key, $blocks);
        self::assertSame(4, $renders);
    }

    public function testBlockSchemaSanitizesRepeaterDefaultsOnNonArrayInputAndEditorMemoizesAuditReport(): void
    {
        $schema = BlockSchema::create()->addRepeater('items', 'Items', [
            new FieldDefinition('title', FieldType::TEXT, 'Title', 'Untitled'),
            new FieldDefinition('url', FieldType::LINK, 'URL', '/default'),
        ], [
            ['title' => 'Partial Default Row'],
        ]);

        $sanitized = $schema->sanitizeData(['items' => 'corrupted-non-array']);
        self::assertSame([
            ['title' => 'Partial Default Row', 'url' => '/default'],
        ], $sanitized['items']);

        $auditRuns = 0;
        $rule = new class($auditRuns) implements PageAuditRuleInterface {
            public function __construct(private int &$runs)
            {
            }

            public function audit(PageKey $pageKey, array $blocks): array
            {
                ++$this->runs;

                return [];
            }
        };

        $form = new FormBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.form' => static fn (): object => $form]),
            ['core.form' => ['type' => 'core.form', 'label' => 'Form', 'group' => 'Interactive']],
        );
        $twig = new Environment(new ArrayLoader([]));
        $editor = new PageEditorComponent(
            new PageManager(new InMemoryStorage(), new EventDispatcher()),
            $registry,
            new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig),
            new PageAuditor([$rule]),
        );

        $editor->blocksJson = json_encode([
            ['id' => 'f1', 'type' => 'core.form', 'v' => 1, 'active' => true, 'data' => []],
        ], JSON_THROW_ON_ERROR);
        $editor->selectedBlockId = 'f1';

        $editor->getAuditReport();
        $editor->getAuditReport();
        self::assertSame(1, $auditRuns);

        // Zero-direction moveRepeaterItem is a clean no-op
        $revBefore = $editor->stateRevision;
        $editor->moveRepeaterItem('f1', 'fields', 0, 0);
        self::assertSame($revBefore, $editor->stateRevision);

        // Mutating blocks invalidates the memoized audit report
        $editor->updateField('f1', 'title', 'Updated Title');
        $editor->getAuditReport();
        self::assertSame(2, $auditRuns);
    }
}
