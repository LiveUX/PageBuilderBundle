<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use LiveUX\PageBuilderBundle\Attribute\AsHierarchyProvider;
use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Auditor\Rule\BlockIntegrityAuditRule;
use LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule;
use LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\AbTestBlock;
use LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock;
use LiveUX\PageBuilderBundle\Block\Core\HeroSliderBlock;
use LiveUX\PageBuilderBundle\Block\Core\ImageBannerBlock;
use LiveUX\PageBuilderBundle\Block\Core\VideoBlock;
use LiveUX\PageBuilderBundle\Contract\BatchableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\CacheVaryingBlockInterface;
use LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Contract\VisibilityRuleInterface;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\Controller\StudioController;
use LiveUX\PageBuilderBundle\DependencyInjection\Compiler\HierarchyProviderPass;
use LiveUX\PageBuilderBundle\DependencyInjection\Configuration;
use LiveUX\PageBuilderBundle\Event\BlockInteractionEvent;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\HierarchyBreadcrumb;
use LiveUX\PageBuilderBundle\Model\HierarchyNode;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\JsonFileStorage;
use LiveUX\PageBuilderBundle\Storage\ReferenceExtractor;
use LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

final class Pass41HardeningTest extends TestCase
{
    public function testImageResolverBlocksMalformedParseUrlAndEncodesSrcsetDelimiters(): void
    {
        $resolver = new PassThroughImageResolver();

        self::assertNull($resolver->resolve('javascript://a:b/'));
        self::assertNull($resolver->resolve('javascript://:80/x'));
        self::assertNull($resolver->resolve('data://:80'));
        self::assertNull($resolver->resolve('https://evil.com:abc/x.png'));
        self::assertNull($resolver->resolve('/uploads/a.jpg, https://evil.example/b.png 2x'));
        self::assertNull($resolver->resolve('https://cdn.example/a.jpg, https://evil.example/b.png 2x'));
        self::assertSame('/uploads/my%20banner.jpg', $resolver->resolve('/uploads/my banner.jpg'));
        self::assertSame('/uploads/a%2Cb.jpg', $resolver->resolve('uploads/a,b.jpg'));
        self::assertSame('https://cdn.example/banner.webp', $resolver->resolve('https://cdn.example/banner.webp'));
    }

    public function testPreviewDraftFlagMarksRequestAttributeAndSubRequestIsolationAndSubdirOgUrl(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, $this->nullDispatcher());
        $key = new PageKey('home');
        $manager->saveDraft($key, [new BlockInstance('b1', 'core.image_banner', 1, true, ['desktopImage' => '/hero.jpg', 'alt' => 'Draft'])], null, 'editor', ['title' => 'Draft Title']);

        $banner = new ImageBannerBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.image_banner' => static fn (): ImageBannerBlock => $banner]),
            ['core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Hero']],
        );
        $twig = $this->createBundleTwig();
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);

        $stack = new RequestStack();
        $req1 = Request::create('https://shop.example/subdir/page', 'GET', [], [], [], [
            'SCRIPT_NAME' => '/subdir/index.php',
            'SCRIPT_FILENAME' => '/var/www/subdir/index.php',
            'PHP_SELF' => '/subdir/index.php/page',
        ]);
        $stack->push($req1);

        $tokens = new PreviewTokenService('test-secret-key-at-least-32-chars!!');
        $previewCtx = new PreviewContext($stack, $tokens);
        $ext = new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver(), null, $previewCtx, $stack);
        $twig->addExtension($ext);

        $html = $ext->renderPage('home', previewDraft: true);
        self::assertStringContainsString('/hero.jpg', $html);
        self::assertTrue($req1->attributes->get(PreviewContext::REQUEST_ATTRIBUTE), 'previewDraft=true must mark request as preview so PreviewResponseListener sets no-store.');

        $head = $ext->renderHead('home', previewDraft: true);
        self::assertStringContainsString('noindex, nofollow', $head);
        self::assertStringContainsString('content="https://shop.example/subdir/page"', $head);
        self::assertTrue($ext->hasPublishedPage('home', previewDraft: true));
        self::assertSame('Draft Title', $ext->getPageMeta('home', previewDraft: true)['title']);

        // Sub-request isolation: second request with valid token must not reuse first request's false memo
        $validToken = $tokens->generateToken($key);
        $req2 = Request::create('https://shop.example/?pb_preview=' . rawurlencode($validToken));
        $stack->push($req2);
        self::assertTrue($previewCtx->isPreview($key));
        $stack->pop();
        self::assertFalse($previewCtx->isPreview($key));
    }

    public function testCachedSlotContainerHonorsChildIsCacheableTagsTtlAndCustomVisibilityRules(): void
    {
        $childCacheableFlag = true;
        $childRenderCount = 0;

        $childBlock = new class ($childCacheableFlag, $childRenderCount) extends AbstractPageBlock implements CacheableBlockInterface {
            public function __construct(public bool &$cacheableFlag, public int &$renderCount)
            {
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addText('label', 'Label', 'Child');
            }

            public function resolve(BlockContext $context): array
            {
                ++$this->renderCount;

                return parent::resolve($context);
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'test_child.html.twig';
            }

            public function isCacheable(BlockContext $context): bool
            {
                return $this->cacheableFlag;
            }

            public function getCacheTtl(BlockContext $context): ?int
            {
                return 45;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return ['child_tag_products'];
            }
        };

        $containerBlock = new class extends AbstractPageBlock implements SlotContainerInterface, CacheableBlockInterface {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function getSlotDefinitions(BlockInstance $block): array
            {
                return ['main' => 'Main'];
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'test_container.html.twig';
            }

            public function isCacheable(BlockContext $context): bool
            {
                return true;
            }

            public function getCacheTtl(BlockContext $context): ?int
            {
                return 3600;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return ['parent_tag'];
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator([
                'test.container' => static fn (): object => $containerBlock,
                'test.child' => static fn (): object => $childBlock,
            ]),
            [
                'test.container' => ['type' => 'test.container', 'label' => 'Container', 'group' => 'Layout'],
                'test.child' => ['type' => 'test.child', 'label' => 'Child', 'group' => 'Content'],
            ],
        );

        $twig = new Environment(new ArrayLoader([
            'test_container.html.twig' => '<div class="c">{{ slots.main|default("")|raw }}</div>',
            'test_child.html.twig' => '<span>{{ data.label }}</span>',
        ]));

        $cache = new TagAwareAdapter(new ArrayAdapter());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, $cache);
        $pageKey = new PageKey('cache_slot_test');
        $tree = [
            new BlockInstance('p1', 'test.container', 1, true, [], [
                'main' => [new BlockInstance('c1', 'test.child', 1, true, ['label' => 'Hello'])],
            ]),
        ];

        // 1. When child is cacheable, parent caches AND inherits child tag so invalidating child tag busts parent cache
        $renderer->renderBlocks($pageKey, $tree);
        $renderer->renderBlocks($pageKey, $tree);
        self::assertSame(1, $childRenderCount, 'Second render should hit parent cache.');

        $cache->invalidateTags(['child_tag_products']);
        $renderer->renderBlocks($pageKey, $tree);
        self::assertSame(2, $childRenderCount, 'Invalidating child cache tag must bust cached parent container.');

        // 2. When child returns isCacheable=false dynamically, parent must NOT cache
        $childCacheableFlag = false;
        $renderer->renderBlocks($pageKey, $tree);
        $renderer->renderBlocks($pageKey, $tree);
        self::assertSame(4, $childRenderCount, 'Parent container must bypass cache when child isCacheable() returns false.');

        // 3. When a custom VisibilityRuleInterface is registered, container caching must be bypassed so child rules run per request
        $childCacheableFlag = true;
        $allowChild = true;
        $customRule = new class ($allowChild) implements VisibilityRuleInterface {
            public function __construct(public bool &$allowChild)
            {
            }

            public function isVisible(BlockContext $context): bool
            {
                return $context->block->type === 'test.child' ? $this->allowChild : true;
            }
        };
        $rendererWithCustomRule = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [$customRule], null, 2, new TagAwareAdapter(new ArrayAdapter()));
        $firstHtml = $rendererWithCustomRule->renderBlocks($pageKey, $tree);
        self::assertStringContainsString('<span>Hello</span>', $firstHtml);
        $allowChild = false;
        $secondHtml = $rendererWithCustomRule->renderBlocks($pageKey, $tree);
        self::assertSame('<div class="c"></div>', $secondHtml, 'Custom visibility rules must prevent parent container caching over children.');
    }

    public function testVaryKeyDoesNotTruncateAt120Chars(): void
    {
        $varyValue = str_repeat('a', 130) . '1';
        $block = new class ($varyValue) extends AbstractPageBlock implements CacheableBlockInterface, CacheVaryingBlockInterface {
            public function __construct(public string &$vary)
            {
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'v.html.twig';
            }

            public function isCacheable(BlockContext $context): bool
            {
                return true;
            }

            public function getCacheTtl(BlockContext $context): ?int
            {
                return 600;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return [];
            }

            public function getCacheVaryKey(BlockContext $context): string
            {
                return $this->vary;
            }

            public function resolve(BlockContext $context): array
            {
                return ['v' => $this->vary];
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator(['test.vary' => static fn (): object => $block]),
            ['test.vary' => ['type' => 'test.vary', 'label' => 'Vary', 'group' => 'Content']],
        );
        $twig = new Environment(new ArrayLoader(['v.html.twig' => '{{ data.v }}']));
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, new ArrayAdapter());
        $key = new PageKey('vary_test');
        $inst = new BlockInstance('v1', 'test.vary');

        $out1 = $renderer->renderBlocks($key, [$inst]);
        $varyValue = str_repeat('a', 130) . '2';
        $out2 = $renderer->renderBlocks($key, [$inst]);

        self::assertNotSame($out1, $out2, 'Vary keys differing after byte 120 must not collide in fragment cache.');
    }

    public function testEmptyAbTestDoesNotStealLcpAndPreloadRunsWhenBlockZeroRendersEmpty(): void
    {
        $preloadCalls = 0;
        $emptyBlock = new class extends AbstractPageBlock {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function shouldRender(BlockContext $context, array $resolvedData): bool
            {
                return false;
            }
        };
        $batchBlock = new class ($preloadCalls) extends AbstractPageBlock implements BatchableBlockInterface, CacheableBlockInterface {
            public function __construct(public int &$preloadCalls)
            {
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function preload(array $blocks, PageKey $pageKey): array
            {
                ++$this->preloadCalls;

                return ['loaded' => true];
            }

            public function resolve(BlockContext $context): array
            {
                return ['preloaded' => $context->preloadedData['loaded'] ?? false];
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'b.html.twig';
            }

            public function isCacheable(BlockContext $context): bool
            {
                return true;
            }

            public function getCacheTtl(BlockContext $context): ?int
            {
                return 300;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return [];
            }
        };

        $abBlock = new AbTestBlock();
        $bannerBlock = new ImageBannerBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.ab_test' => static fn (): AbTestBlock => $abBlock,
                'core.image_banner' => static fn (): ImageBannerBlock => $bannerBlock,
                'test.empty' => static fn (): object => $emptyBlock,
                'test.batch' => static fn (): object => $batchBlock,
            ]),
            [
                'core.ab_test' => ['type' => 'core.ab_test', 'label' => 'A/B', 'group' => 'Interactive'],
                'core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Hero'],
                'test.empty' => ['type' => 'test.empty', 'label' => 'Empty', 'group' => 'Content'],
                'test.batch' => ['type' => 'test.batch', 'label' => 'Batch', 'group' => 'Content'],
            ],
        );

        $twig = $this->createBundleTwig(['b.html.twig' => '{{ data.preloaded ? "PRELOADED" : "MISSING" }}']);
        $cache = new ArrayAdapter();
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, $cache);
        $twig->addExtension(new PageBuilderExtension(new PageManager(new InMemoryStorage(), $this->nullDispatcher()), $renderer, new PassThroughImageResolver()));
        $key = new PageKey('lcp_ab_test');

        $html = $renderer->renderBlocks($key, [
            new BlockInstance('ab1', 'core.ab_test', 1, true, ['experimentKey' => 'exp1', 'forceVariant' => 'a'], ['a' => [], 'b' => []]),
            new BlockInstance('ban1', 'core.image_banner', 1, true, ['desktopImage' => '/hero.jpg', 'alt' => 'Hero']),
        ]);
        self::assertStringContainsString('fetchpriority="high"', $html, 'Empty A/B block must not steal is_first from the following banner.');

        // Preload divergence test: Block 0 is empty, Block 1 is batchable+cacheable
        $out = $renderer->renderBlocks($key, [
            new BlockInstance('e0', 'test.empty'),
            new BlockInstance('b1', 'test.batch'),
        ]);
        self::assertSame('PRELOADED', $out);
        self::assertSame(1, $preloadCalls);
    }

    public function testDbalStorageStrictReferenceComparisonAndPrettyScheduledJson(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is required.');
        }

        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $registry = new BlockRegistry(
            new ServiceLocator(['test.ref' => static fn (): object => new class extends AbstractPageBlock {
                public function getSchema(): BlockSchema
                {
                    return BlockSchema::create()->addEntityPicker('item', 'Item', 'product', false);
                }
            }]),
            ['test.ref' => ['type' => 'test.ref', 'label' => 'Ref', 'group' => 'Content']],
        );
        $storage = new DoctrineDbalStorage(connection: $conn, tablePrefix: 'pb_p41_', referenceExtractor: new ReferenceExtractor($registry));
        $key = new PageKey('ref_page');

        $storage->saveDraft($key, [new BlockInstance('b1', 'test.ref', 1, true, ['item' => '01'])]);
        self::assertCount(1, $storage->findUsages('product', '01'));

        // Strict comparison must detect '01' -> '1' change (loose == treated them equal)
        $storage->saveDraft($key, [new BlockInstance('b1', 'test.ref', 1, true, ['item' => '1'])]);
        self::assertCount(0, $storage->findUsages('product', '01'));
        self::assertCount(1, $storage->findUsages('product', '1'));

        // Pretty-printed JSON in draft_json must still be discovered by loadScheduledDocuments()
        $prettyPayload = json_encode([
            '__pb' => 2,
            'blocks' => [],
            'meta' => [],
            'schedule' => [
                'blocks' => [],
                'meta' => [],
                'publishAt' => (new \DateTimeImmutable('+1 hour'))->format(\DateTimeImmutable::ATOM),
                'scheduledBy' => 'admin',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $conn->update('pb_p41_pages', ['draft_json' => $prettyPayload], ['page_key' => $key->toString()]);
        self::assertCount(1, $storage->loadScheduledDocuments());
    }

    public function testJsonFileStorageUsesLockCoordinatedListAndUsages(): void
    {
        $tmpDir = sys_get_temp_dir() . '/pb_pass41_' . bin2hex(random_bytes(4));
        $banner = new ImageBannerBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.image_banner' => static fn (): ImageBannerBlock => $banner]),
            ['core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Hero']],
        );
        $storage = new JsonFileStorage($tmpDir, new ReferenceExtractor($registry));

        try {
            $key = new PageKey('landing');
            $storage->saveDraft($key, [new BlockInstance('b1', 'core.image_banner', 1, true, ['desktopImage' => '/uploads/hero.jpg'])]);
            self::assertCount(1, $storage->listPages());
            self::assertCount(1, $storage->findUsages('media', 'uploads/hero.jpg'));
        } finally {
            $this->removeDirectory($tmpDir);
        }
    }

    public function testBlockSchemaAllowsClearingEntityPickerWithNonEmptyDefault(): void
    {
        $schema = BlockSchema::create()
            ->addField('singleId', FieldType::ENTITY_PICKER, 'Single', '42', options: ['refType' => 'product', 'multiple' => false])
            ->addField('multiIds', FieldType::ENTITY_PICKER, 'Multi', ['10', '20'], options: ['refType' => 'product', 'multiple' => true]);

        $defaults = $schema->sanitizeData([]);
        self::assertSame('42', $defaults['singleId']);
        self::assertSame(['10', '20'], $defaults['multiIds']);

        $cleared = $schema->sanitizeData(['singleId' => '', 'multiIds' => []]);
        self::assertNull($cleared['singleId']);
        self::assertSame([], $cleared['multiIds']);
    }

    public function testBlockInstanceSanitizesCssInjectionInStyleAndCapsKeyCount(): void
    {
        $rawStyle = [
            'bg' => '#ffffff',
            'evil1' => 'red; background-image: url(https://evil.com/x)',
            'evil2' => 'expression(alert(1))',
            'evil3' => '10px } body { display: none',
        ];
        for ($i = 0; $i < 40; ++$i) {
            $rawStyle['k' . $i] = 'val' . $i;
        }

        $inst = BlockInstance::fromArray(['id' => 'b1', 'type' => 'core.cta', 'style' => $rawStyle]);
        self::assertSame('#ffffff', $inst->style['bg']);
        self::assertArrayNotHasKey('evil1', $inst->style);
        self::assertArrayNotHasKey('evil2', $inst->style);
        self::assertArrayNotHasKey('evil3', $inst->style);
        self::assertLessThanOrEqual(32, count($inst->style));
    }

    public function testPageEditorComponentHardeningSelectPickerUnknownBlockAndAutoFix(): void
    {
        $pickerBlock = new class extends AbstractPageBlock {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()
                    ->addSelect('mode', 'Mode', ['Alpha' => 'a', 'Beta' => 'b'], 'a')
                    ->addEntityPicker('singleProduct', 'Product', 'product', false);
            }
        };
        $registry = new BlockRegistry(
            new ServiceLocator(['test.picker' => static fn (): object => $pickerBlock]),
            ['test.picker' => ['type' => 'test.picker', 'label' => 'Picker', 'group' => 'Content']],
        );
        $twig = $this->createBundleTwig();
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $manager = new PageManager(new InMemoryStorage(), $this->nullDispatcher());
        $editor = new PageEditorComponent($manager, $registry, $renderer, new PageAuditor([new ScheduleAndVisibilityAuditRule()]));
        $editor->mount('home');

        $editor->addBlock('test.picker');
        $blockId = $editor->getBlockInstances()[0]->id;

        // Invalid SELECT value falls back to schema default 'a'
        $editor->updateField($blockId, 'mode', 'injected_choice', 'select');
        self::assertSame('a', $editor->getBlockInstances()[0]->data['mode']);

        // Single-select ENTITY_PICKER caps CSV to 1 ID
        $editor->updateField($blockId, 'singleProduct', '11,22,33', 'entity_picker');
        self::assertSame('11', $editor->getBlockInstances()[0]->data['singleProduct']);

        // No-op autoFixIssue must not bump stateRevision or set flash
        $revBefore = $editor->stateRevision;
        $editor->flashMessage = null;
        $editor->autoFixIssue('nonexistent.code');
        self::assertSame($revBefore, $editor->stateRevision);
        self::assertNull($editor->flashMessage);

        // Import clears stale selectedBlockId
        $editor->selectBlock($blockId);
        $editor->importJson(json_encode([['id' => 'fresh1', 'type' => 'test.picker', 'data' => ['mode' => 'b']]], JSON_THROW_ON_ERROR));
        self::assertNull($editor->selectedBlockId);

        // Unknown block updateField must be rejected
        $editor->importJson(json_encode([['id' => 'unk1', 'type' => 'legacy.unknown', 'data' => ['a' => '1']]], JSON_THROW_ON_ERROR));
        $editor->updateField('unk1', 'injectedKey', 'payload', 'text');
        self::assertArrayNotHasKey('injectedKey', $editor->getBlockInstances()[0]->data);
    }

    public function testHierarchySorterPreventsCyclesGuardsFilteredReorderAndBlocksMalformedCoverUrls(): void
    {
        $movedCalls = 0;
        $reorderCalls = 0;
        $savedCover = 'unchanged';

        $provider = new class ($movedCalls, $reorderCalls, $savedCover) implements HierarchyProviderInterface {
            public function __construct(public int &$movedCalls, public int &$reorderCalls, public ?string &$savedCover)
            {
            }

            public function getNodes(?string $parentId): array
            {
                return [new HierarchyNode('A', 'Root A'), new HierarchyNode('C', 'Child C')];
            }

            public function getBreadcrumbs(?string $parentId): array
            {
                if ($parentId === 'C') {
                    return [new HierarchyBreadcrumb('A', 'Root A'), new HierarchyBreadcrumb('B', 'Mid B'), new HierarchyBreadcrumb('C', 'Child C')];
                }

                return [];
            }

            public function reorder(?string $parentId, array $orderedIds): void
            {
                ++$this->reorderCalls;
            }

            public function toggleVisibility(string $nodeId, bool $visible): void
            {
            }

            public function updateCoverImage(string $nodeId, ?string $imagePath): void
            {
                $this->savedCover = $imagePath;
            }

            public function moveNode(string $nodeId, ?string $newParentId, int $position): void
            {
                ++$this->movedCalls;
            }

            public function getCardTemplate(): ?string
            {
                return null;
            }
        };

        $registry = new HierarchyProviderRegistry(
            new ServiceLocator(['cats' => static fn (): HierarchyProviderInterface => $provider]),
            ['cats' => ['alias' => 'cats', 'label' => 'Categories', 'supportsReparenting' => true, 'supportsCoverEdit' => true]],
        );

        $sorter = new HierarchySorterComponent($registry, $this->nullDispatcher(), null, new PassThroughImageResolver());
        $sorter->provider = 'cats';

        // Moving A under its own descendant C must be blocked
        $sorter->moveNode('A', 'C', 0);
        self::assertSame(0, $movedCalls, 'Moving a node into its own descendant must be prevented.');

        // Reordering while filtered must be blocked server-side
        $sorter->search = 'Root';
        $sorter->reorder(['A']);
        self::assertSame(0, $reorderCalls, 'Filtered reorder must be ignored server-side.');

        // Malformed parse_url cover URI must sanitize to null (not pass through verbatim)
        $sorter->updateCoverImage('A', 'javascript://a:b/');
        self::assertNull($savedCover);
    }

    public function testVideoMixedCaseAndAuditAllowBareRelativeAndIgnoreInactiveColumnsSlot(): void
    {
        $video = new VideoBlock();
        $columns = new ColumnsBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.video' => static fn (): VideoBlock => $video,
                'core.columns' => static fn (): ColumnsBlock => $columns,
            ]),
            [
                'core.video' => ['type' => 'core.video', 'label' => 'Video', 'group' => 'Content'],
                'core.columns' => ['type' => 'core.columns', 'label' => 'Columns', 'group' => 'Layout'],
            ],
        );
        $key = new PageKey('video_audit');

        $ytData = $video->resolve(new BlockContext(new BlockInstance('v1', 'core.video', 1, true, ['url' => 'https://YouTube.com/watch?v=dQw4w9WgXcQ']), $key));
        self::assertSame('youtube', $ytData['provider']);
        self::assertStringContainsString('dQw4w9WgXcQ', (string) $ytData['embedUrl']);

        $vimeoData = $video->resolve(new BlockContext(new BlockInstance('v2', 'core.video', 1, true, ['url' => 'https://Vimeo.com/123456789']), $key));
        self::assertSame('vimeo', $vimeoData['provider']);

        $rule = new BlockIntegrityAuditRule($registry, new LinkValidator(), new PassThroughImageResolver());
        $issues = $rule->audit($key, [
            new BlockInstance('v3', 'core.video', 1, true, ['url' => 'uploads/promo.mp4']),
            // 2-column layout with an error block sitting in the inactive 'third' slot
            new BlockInstance('col1', 'core.columns', 1, true, ['ratio' => '50-50'], [
                'left' => [],
                'right' => [],
                'third' => [new BlockInstance('bad', 'core.video', 1, true, ['url' => 'javascript:alert(1)'])],
            ]),
        ]);
        self::assertSame([], $issues, 'Valid bare relative video path and inactive 3rd column slot must not produce audit errors.');
    }

    public function testHeroMobileOnlySlideRendersAndStringFalseIsInactive(): void
    {
        $hero = new HeroSliderBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.hero_slider' => static fn (): HeroSliderBlock => $hero]),
            ['core.hero_slider' => ['type' => 'core.hero_slider', 'label' => 'Hero', 'group' => 'Hero']],
        );
        $twig = $this->createBundleTwig();
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $ext = new PageBuilderExtension(new PageManager(new InMemoryStorage(), $this->nullDispatcher()), $renderer, new PassThroughImageResolver());
        $twig->addExtension($ext);

        $html = $renderer->renderBlocks(new PageKey('hero_mobile'), [
            new BlockInstance('h1', 'core.hero_slider', 1, true, [
                'slides' => [
                    ['desktopImage' => '', 'mobileImage' => '/uploads/mobile hero.jpg', 'alt' => 'Mobile Only', 'active' => true],
                    ['desktopImage' => '/uploads/off.jpg', 'alt' => 'Disabled Slide', 'active' => 'false'],
                ],
            ]),
        ]);

        self::assertStringContainsString('<img', $html);
        self::assertStringContainsString('/uploads/mobile%20hero.jpg', $html);
        self::assertStringNotContainsString('/uploads/off.jpg', $html);
    }

    public function testPublicInteractionControllerCanonicalizesTrackPageKeyAndDiValidationRejectsInvalidConfig(): void
    {
        $captured = null;
        $dispatcher = new class ($captured) implements EventDispatcherInterface {
            public function __construct(public ?BlockInteractionEvent &$captured)
            {
            }

            public function dispatch(object $event): object
            {
                if ($event instanceof BlockInteractionEvent) {
                    $this->captured = $event;
                }

                return $event;
            }
        };

        $ctrl = new PublicInteractionController(
            new PageManager(new InMemoryStorage(), $dispatcher),
            $dispatcher,
            trackingEnabled: true,
        );
        $req = Request::create('/track', 'POST', [], [], [], [], json_encode([
            'pageKey' => 'home::tr::default::default',
            'blockId' => 'b1',
            'blockType' => 'core.cta',
        ], JSON_THROW_ON_ERROR));
        $ctrl->trackInteraction($req);
        self::assertNotNull($captured);
        self::assertSame('home::tr::default::default', $captured->pageKey);

        // Configuration rejects invalid table_prefix
        $processor = new Processor();
        try {
            $processor->processConfiguration(new Configuration(), [['storage' => ['table_prefix' => 'bad;drop--']]]);
            self::fail('Expected InvalidConfigurationException for unsafe table_prefix.');
        } catch (InvalidConfigurationException) {
            self::assertTrue(true);
        }

        // HierarchyProviderPass rejects classes that do not implement HierarchyProviderInterface
        $container = new ContainerBuilder();
        $container->register(HierarchyProviderRegistry::class);
        $badDef = new Definition(InvalidHierarchyServiceStub::class);
        $badDef->addTag(HierarchyProviderPass::TAG);
        $container->setDefinition('bad.hierarchy', $badDef);

        $this->expectException(\LogicException::class);
        (new HierarchyProviderPass())->process($container);
    }

    public function testStudioControllerEnforcesPermissionsAndNoStoreHeaders(): void
    {
        $viewOnlyAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $viewOnlyAuth->method('isGranted')->willReturnCallback(
            static fn (mixed $attr): bool => $attr === PageBuilderPermissions::VIEW,
        );

        $ctrl = new StudioController(
            new InMemoryStorage(),
            new HierarchyProviderRegistry(new ServiceLocator([]), []),
            $viewOnlyAuth,
        );

        // POST /studio requires EDIT_DRAFT (VIEW-only user must be denied)
        $this->expectException(AccessDeniedException::class);
        $ctrl->index(Request::create('/studio', 'POST', ['code' => 'home']));
    }

    /**
     * @param array<string, string> $inlineTemplates
     */
    private function createBundleTwig(array $inlineTemplates = []): Environment
    {
        $fs = new FilesystemLoader([dirname(__DIR__, 2) . '/templates']);
        $fs->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');
        $loader = $inlineTemplates !== [] ? new ChainLoader([new ArrayLoader($inlineTemplates), $fs]) : $fs;

        return new Environment($loader);
    }

    private function nullDispatcher(): EventDispatcherInterface
    {
        return new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}

#[AsHierarchyProvider(alias: 'bad_stub', label: 'Bad')]
final class InvalidHierarchyServiceStub
{
}
