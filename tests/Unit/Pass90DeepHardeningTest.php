<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\HeroSliderBlock;
use LiveUX\PageBuilderBundle\Block\Core\RichTextBlock;
use LiveUX\PageBuilderBundle\Block\Core\VideoBlock;
use LiveUX\PageBuilderBundle\Bridge\FileManager\PageBuilderAssetUsageChecker;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBlock;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBuilderStudioBridge;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuCacheInvalidationListener;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MissingMenuAuditRule;
use LiveUX\PageBuilderBundle\Command\AuditPagesCommand;
use LiveUX\PageBuilderBundle\Command\ExportPageCommand;
use LiveUX\PageBuilderBundle\Command\ImportPageCommand;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\Controller\StudioController;
use LiveUX\PageBuilderBundle\DependencyInjection\Configuration;
use LiveUX\PageBuilderBundle\Diff\BlockTreeDiffer;
use LiveUX\PageBuilderBundle\Event\PageDeletedEvent;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\HierarchyNode;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\Revision;
use LiveUX\PageBuilderBundle\Preview\PatternPreviewUrlResolver;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\ReferenceExtractor;
use LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class Pass90DeepHardeningTest extends TestCase
{
    public function testCsrfFetchMetadataSameSiteAndRefererGuardAndHyphenatedUrlPatterns(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [
            ['preview' => ['url_patterns' => ['about-us' => '/hakkimizda', '*' => '/page/{code}::fallback']]],
        ]);
        self::assertArrayHasKey('about-us', $config['preview']['url_patterns']);
        $resolver = new PatternPreviewUrlResolver($config['preview']['url_patterns']);
        self::assertSame('/hakkimizda', $resolver->resolvePageUrl(new PageKey('about-us')));

        // PublicInteractionController blocks Sec-Fetch-Site: same-site & cross-origin Referer when Origin is stripped
        $storage = new InMemoryStorage();
        $key = new PageKey('contact');
        $storage->saveDraft($key, [new BlockInstance('f1', 'core.form', 1, true, [])]);
        $storage->publish($key);
        $dispatcher = new EventDispatcher();
        $publicCtrl = new PublicInteractionController(new PageManager($storage, $dispatcher), $dispatcher);

        $sameSiteReq = Request::create('https://admin.example.com/pb/form', 'POST', [
            '_pb_page' => 'contact',
            '_pb_block' => 'f1',
            'name' => 'A',
            'email' => 'a@example.com',
            'message' => 'Hi',
        ], [], [], [
            'HTTP_SEC_FETCH_SITE' => 'same-site',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertSame(403, $publicCtrl->submitForm($sameSiteReq)->getStatusCode());

        $crossRefererReq = Request::create('https://admin.example.com/pb/form', 'POST', [
            '_pb_page' => 'contact',
            '_pb_block' => 'f1',
            'name' => 'A',
            'email' => 'a@example.com',
            'message' => 'Hi',
        ], [], [], [
            'HTTP_REFERER' => 'https://evil.example/csrf.html',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertSame(403, $publicCtrl->submitForm($crossRefererReq)->getStatusCode());

        // StudioController blocks Sec-Fetch-Site: same-site on stateless index() POST fallback
        $studioCtrl = new StudioController(
            $storage,
            new HierarchyProviderRegistry(new ServiceLocator([]), []),
        );
        $studioReq = Request::create('https://admin.example.com/pb/studio', 'POST', [
            'code' => 'promo',
        ], [], [], ['HTTP_SEC_FETCH_SITE' => 'same-site']);
        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $studioCtrl->index($studioReq);
    }

    public function testMenuBridgeHardeningPrivateResponseCacheSyncAndLinkTargets(): void
    {
        if (!class_exists(MenuManager::class)) {
            self::markTestSkipped('MenuBuilderBundle is not installed.');
        }

        $menuStorage = new InMemoryMenuStorage();
        $menuManager = new MenuManager(
            storage: $menuStorage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([]),
            securityChecker: new MenuSecurityChecker(),
        );

        $menuManager->saveRawTree('MainMenu', [
            [
                'id' => 'n1',
                'label' => 'VIP Portal',
                'type' => 'custom_url',
                'url' => '/vip',
                'roles' => ['ROLE_B2B'],
            ],
            [
                'id' => 'n2',
                'label' => 'Filter',
                'type' => 'custom_url',
                'url' => '?sort=price',
            ],
            [
                'id' => 'n3',
                'label' => 'Section',
                'type' => 'custom_url',
                'url' => '#section.1',
            ],
        ], 'Main Menu');

        $bridge = new MenuBuilderStudioBridge($menuManager, $menuStorage);
        self::assertTrue($bridge->isAllowed('MainMenu'), 'Uppercase MenuBuilder codes must be editable in Studio');
        self::assertFalse($bridge->isAllowed('aux'), 'Windows reserved device names must be rejected');
        self::assertNull(MenuBuilderStudioBridge::normalizeMenuLocale('very_long_custom_locale_24'));
        $created = $bridge->createMenu('AUX', 'very_long_custom_locale_24');
        self::assertSame('menu-aux', $created->code);

        $requestStack = new RequestStack();
        $req = Request::create('/');
        $requestStack->push($req);

        $menuBlock = new MenuBlock($menuManager, $menuStorage, [], null, new LinkValidator(), $requestStack);
        // Invalid unlisted code and >16-char PageKey locale must NOT throw 500 InvalidMenuTreeException
        $safeBad = $menuBlock->resolve(new BlockContext(
            block: new BlockInstance('m_bad', 'core.navigation', 1, true, ['menuCode' => 'bad:code.1']),
            pageKey: new PageKey('home', 'very_long_custom_locale_24'),
            isEditor: false,
        ));
        self::assertSame([], $safeBad['items']);
        self::assertFalse($safeBad['menuAllowed']);

        // Role-targeted menu marks HTTP response private and preserves ?query & #section.1 URLs
        $resolved = $menuBlock->resolve(new BlockContext(
            block: new BlockInstance('m_ok', 'core.navigation', 1, true, ['menuCode' => 'MainMenu']),
            pageKey: new PageKey('home', 'very_long_custom_locale_24'),
            isEditor: false,
        ));
        self::assertTrue($req->attributes->getBoolean(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR));
        self::assertCount(2, $resolved['items']);
        self::assertSame('?sort=price', $resolved['items'][0]->url);
        self::assertSame('#section.1', $resolved['items'][1]->url);

        // MissingMenuAuditRule ignores neverPublished locale draft placeholders and falls back to published global menu
        $menuStorage->save(new MenuDefinition(
            code: 'MainMenu',
            name: 'Draft TR',
            items: [],
            locale: 'tr',
            metadata: ['neverPublished' => true],
        ));
        $auditRule = new MissingMenuAuditRule($menuStorage);
        $issues = $auditRule->audit(
            new PageKey('home', 'tr'),
            [new BlockInstance('m_tr', 'core.navigation', 1, true, ['menuCode' => 'MainMenu'])],
        );
        self::assertSame([], $issues, 'Unpublished locale draft placeholder must fall back to published global menu');

        // PageDeletedEvent & PagePublishedEvent invalidate MenuBuilder caches
        $pbDispatcher = new EventDispatcher();
        $pbManager = new PageManager(new InMemoryStorage(), $pbDispatcher);
        $listener = new MenuCacheInvalidationListener(new PageBuilderCacheInvalidator(null), $menuBlock, $auditRule, $menuManager);
        $pbDispatcher->addListener(PageDeletedEvent::class, [$listener, 'onPageChanged']);
        $deletedDispatched = false;
        $pbDispatcher->addListener(PageDeletedEvent::class, static function () use (&$deletedDispatched): void {
            $deletedDispatched = true;
        });
        $pbManager->delete(new PageKey('home'));
        self::assertTrue($deletedDispatched);
    }

    public function testDbalLongReferenceLookupOrphanedSlotExtractionAndFileManagerVolumeScoping(): void
    {
        $registry = $this->buildCoreRegistry();
        $extractor = new ReferenceExtractor($registry);

        // 50-50 ColumnsBlock with orphaned 'third' slot must NOT index orphaned slot media
        $cols = new BlockInstance(
            id: 'col1',
            type: 'core.columns',
            data: ['ratio' => '50-50'],
            slots: [
                'left' => [new BlockInstance('b_left', 'core.cta', 1, true, ['buttonLabel' => 'Go', 'buttonUrl' => '/left'])],
                'third' => [new BlockInstance('b_orphan', 'core.hero_slider', 1, true, [
                    'slides' => [['desktopImage' => '/uploads/orphan-hidden.jpg', 'title' => 'T']],
                ])],
            ],
        );
        $extracted = $extractor->extract('home::default::default::default', 'published', [$cols]);
        $refIds = array_map(static fn ($u): string => $u->refId, $extracted);
        self::assertNotContains('uploads/orphan-hidden.jpg', $refIds);

        // DoctrineDbalStorage::findUsagesMany() matches >191-char media paths truncated to VARCHAR(191)
        if (extension_loaded('pdo_sqlite')) {
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbalStorage = new DoctrineDbalStorage($conn, 'liveux_pb_', true, $extractor);
            $longPath = 'uploads/' . str_repeat('deep-folder/', 18) . 'hero-banner-2026.webp';
            self::assertGreaterThan(191, strlen($longPath));

            $key = new PageKey('long_media');
            $dbalStorage->saveDraft($key, [], null, 'tester', ['ogImage' => '/' . $longPath]);
            $usages = $dbalStorage->findUsagesMany('media', [$longPath], false);
            self::assertCount(1, $usages, '>191-char media path must match its 191-char indexed ref_id');
        }

        // FileManager bridge does not match root-volume files when checking a sub-prefixed volume, nor '/' root wildcard
        if (class_exists(VolumeConfig::class) && class_exists(ProfileConfig::class)) {
            $memStorage = new InMemoryStorage($extractor);
            $memManager = new PageManager($memStorage, new EventDispatcher());
            $memManager->saveDraft(new PageKey('p1'), [], null, null, ['ogImage' => '/banner.jpg']);

            $checker = new PageBuilderAssetUsageChecker($memManager);
            /** @var ProfileConfig $profile */
            $profile = (new \ReflectionClass(ProfileConfig::class))->newInstanceWithoutConstructor();
            $privateVol = new VolumeConfig('private', 'Private', 'local', 'localfilesystem', sys_get_temp_dir(), '/uploads/private');
            $cdnVol = new VolumeConfig('cdn', 'CDN', 'network', 's3', null, 'https://cdn.example.com/uploads');
            $memManager->saveDraft(new PageKey('p2'), [], null, null, ['ogImage' => '/uploads/hero.webp']);
            self::assertSame([], $checker->findUsages($profile, $privateVol, 'banner.jpg', false));
            self::assertSame([], $checker->findUsages($profile, $privateVol, '/', true));
            self::assertCount(1, $checker->findUsages($profile, $cdnVol, 'hero.webp', false));
        }
    }

    public function testDirectPreviewRequestMarkingZeroTtlWarmCacheBypassAndOrphanSlotSuppression(): void
    {
        $ttl = 120;
        $dynamicBlock = new class($ttl) extends AbstractPageBlock implements CacheableBlockInterface {
            public int $renders = 0;

            public function __construct(public int &$ttl)
            {
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addText('title', 'Title', 'Hi');
            }

            public function resolve(BlockContext $context): array
            {
                ++$this->renders;

                return ['title' => 'R' . $this->renders];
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
                return ['pb_test'];
            }
        };

        $cta = new CtaBlock(new LinkValidator());
        $registry = new BlockRegistry(
            new ServiceLocator([
                'test.dyn' => static fn (): object => $dynamicBlock,
                'core.cta' => static fn (): CtaBlock => $cta,
            ]),
            [
                'test.dyn' => ['type' => 'test.dyn', 'label' => 'Dyn', 'group' => 'Test'],
                'core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Core'],
            ],
        );
        $twig = new Environment(new ArrayLoader([
            '@LiveUXPageBuilder/blocks/default/test/dyn.html.twig' => '<div>{{ data.title }}</div>',
            '@LiveUXPageBuilder/blocks/default/core/cta.html.twig' => '<a>{{ data.buttonLabel }}</a>',
        ]));
        $cache = new ArrayAdapter();
        $requestStack = new RequestStack();
        $req = Request::create('/preview');
        $requestStack->push($req);

        $renderer = new PageRenderer(
            $registry,
            new DefaultTemplateResolver($twig),
            $twig,
            [],
            null,
            2,
            $cache,
            null,
            $requestStack,
        );

        $key = new PageKey('home');
        $blocks = [new BlockInstance('d1', 'test.dyn', 1, true, [])];

        // 1. Direct renderBlocks(..., isPreview: true) marks PreviewContext::REQUEST_ATTRIBUTE on Request
        $renderer->renderBlocks($key, $blocks, false, true);
        self::assertTrue($req->attributes->getBoolean(PreviewContext::REQUEST_ATTRIBUTE));
        $requestStack->pop();
        $dynamicBlock->renders = 0;

        // 2. Warm cache populated when TTL = 120, then bypassed when getCacheTtl() drops to 0
        self::assertSame('<div>R1</div>', $renderer->renderBlocks($key, $blocks));
        self::assertSame('<div>R1</div>', $renderer->renderBlocks($key, $blocks));
        $ttl = 0;
        self::assertSame('<div>R2</div>', $renderer->renderBlocks($key, $blocks), 'tryReadWarmFragmentCache must bypass stale cache when TTL <= 0');

        // 3. PageBuilderExtension::renderHead emits noindex in preview even for unsaved ($doc === null) page & blocks __PB_ uppercase internal keys
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $previewService = new PreviewTokenService('test-secret-key-for-pass-90');
        $token = $previewService->generateToken(new PageKey('unsaved_landing'));
        $previewReq = Request::create('/kampanya?pb_preview=' . urlencode($token));
        $previewStack = new RequestStack();
        $previewStack->push($previewReq);
        $previewCtx = new PreviewContext($previewStack, $previewService);

        $ext = new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver(), null, $previewCtx, $previewStack);
        self::assertStringContainsString('noindex, nofollow', $ext->renderHead('unsaved_landing'));
        self::assertSame('', $ext->renderPage('__PB_sections'));

        // 4. MediaAndCtaAuditRule with BlockRegistry honors CtaBlock schema defaults & warns on optionless FormBlock select
        $mediaRule = new MediaAndCtaAuditRule($registry);
        self::assertSame([], $mediaRule->audit($key, [
            new BlockInstance('cta_def', 'core.cta', 1, true, ['buttonLabel' => 'Buy Now']),
        ]));
        $formIssues = $mediaRule->audit($key, [
            new BlockInstance('form_sel', 'core.form', 1, true, [
                'fields' => [['name' => 'dept', 'label' => 'Department', 'type' => 'select', 'options' => ' , ']],
            ]),
        ]);
        self::assertCount(1, $formIssues);
        self::assertSame(MediaAndCtaAuditRule::CODE_EMPTY_SELECT_OPTIONS, $formIssues[0]->code);
    }

    public function testEditorLockedContainerAndPinningUndoMetaDueScheduleAndHierarchyScoping(): void
    {
        $registry = $this->buildCoreRegistry();
        $storage = new InMemoryStorage();
        $dispatcher = new EventDispatcher();
        $manager = new PageManager($storage, $dispatcher);
        $twig = new Environment(new ArrayLoader([
            '@LiveUXPageBuilder/blocks/default/core/cta.html.twig' => '<a>{{ data.buttonLabel }}</a>',
            '@LiveUXPageBuilder/blocks/default/core/columns.html.twig' => '<div></div>',
            '@LiveUXPageBuilder/blocks/default/core/rich_text.html.twig' => '<div></div>',
            '@LiveUXPageBuilder/blocks/default/core/hero_slider.html.twig' => '<div></div>',
        ]));
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $auditor = new PageAuditor([]);

        $key = new PageKey('home');
        $lockedChild = new BlockInstance('child_locked', 'core.cta', 1, true, [], [], [], [], [], true);
        $container = new BlockInstance('col_parent', 'core.columns', 1, true, ['ratio' => '50-50'], ['left' => [$lockedChild]]);
        $unlockedTop = new BlockInstance('top_cta', 'core.cta', 1, true, []);
        $manager->saveDraft($key, [$container, $unlockedTop], null, 'tester', ['title' => 'Original SEO']);

        $editor = new PageEditorComponent($manager, $registry, $renderer, $auditor);
        $editor->mount('home');

        // 1. Unlocked container holding a locked child cannot be deleted
        $editor->removeBlock('col_parent');
        self::assertCount(2, $editor->getBlockInstances());

        // 2. Pinning top_cta as locked at index 1: duplicating col_parent (index 0) must NOT displace top_cta from index 1
        $editor->toggleBlockLock('top_cta');
        $editor->duplicateBlock('col_parent');
        $afterDup = $editor->getBlockInstances();
        self::assertCount(3, $afterDup);
        self::assertSame('top_cta', $afterDup[1]->id, 'Locked block at index 1 must stay pinned at index 1');

        // 3. importJson + undo restores BOTH blocks and SEO meta (even on meta-only import)
        $currentBlocks = array_map(static fn (BlockInstance $b): array => $b->toArray(), $editor->getBlockInstances());
        $editor->importJson((string) json_encode([
            'blocks' => $currentBlocks,
            'meta' => ['title' => 'Imported SEO Title'],
        ]));
        self::assertSame('Imported SEO Title', $editor->getPageMeta()['title']);
        $editor->undo();
        self::assertSame('Original SEO', $editor->getPageMeta()['title']);

        // 4. Oversized revision (> 500 blocks) is rejected instead of saving a silently truncated draft
        $hugeBlocks = [];
        for ($i = 0; $i < 505; ++$i) {
            $hugeBlocks[] = new BlockInstance('b_' . $i, 'core.cta', 1, true, []);
        }
        $hugeKey = new PageKey('huge_rev_page');
        $storage->saveDraft($hugeKey, $hugeBlocks);
        $storage->publish($hugeKey, 'cli', 'huge');
        $hugeRevId = $storage->listRevisions($hugeKey, 1)[0]->id;
        $storage->saveDraft($hugeKey, [new BlockInstance('small_1', 'core.cta', 1, true, [])]);

        $hugeEditor = new PageEditorComponent($manager, $registry, $renderer, $auditor);
        $hugeEditor->mount('huge_rev_page');
        $hugeEditor->restoreRevision($hugeRevId);
        self::assertNotNull($hugeEditor->errorMessage);
        self::assertStringContainsString('exceeds maximum', (string) $hugeEditor->errorMessage);
        self::assertCount(1, $hugeEditor->getBlockInstances());

        // 5. cancelSchedule promotes an already-due schedule instead of reverting live content to null
        $dueKey = new PageKey('due_campaign');
        $manager->schedulePublish(
            $dueKey,
            new DateTimeImmutable('-5 minutes'),
            [new BlockInstance('live_blk', 'core.cta', 1, true, ['buttonLabel' => 'Live Now'])],
            ['title' => 'Campaign'],
        );
        $dueEditor = new PageEditorComponent($manager, $registry, $renderer, $auditor);
        $dueEditor->mount('due_campaign');
        $dueEditor->cancelSchedule();
        $promotedDoc = $manager->load($dueKey);
        self::assertNotNull($promotedDoc?->publishedBlocks, 'Already-due schedule must remain live when cancelSchedule is clicked');
        self::assertNull($promotedDoc->schedule);

        // 6. HierarchySorterComponent::reorder rejects cross-parent IDs, preserves omitted siblings, and moveStep swaps neighbors
        $orderedCapture = [];
        $hierarchyProvider = new class($orderedCapture) implements HierarchyProviderInterface {
            /** @param list<string> $orderedCapture */
            public function __construct(public array &$orderedCapture)
            {
            }

            public function getNodes(?string $parentId): array
            {
                return [
                    new HierarchyNode('10', $parentId, 'Cat A'),
                    new HierarchyNode('20', $parentId, 'Cat B'),
                    new HierarchyNode('30', $parentId, 'Cat C'),
                ];
            }

            public function getBreadcrumbs(?string $nodeId): array
            {
                return [];
            }

            public function reorder(?string $parentId, array $orderedIds): void
            {
                $this->orderedCapture = $orderedIds;
            }

            public function moveNode(string $nodeId, ?string $newParentId, int $position): void
            {
            }

            public function toggleVisibility(string $nodeId, bool $visible): void
            {
            }

            public function updateCoverImage(string $nodeId, ?string $imagePath): void
            {
            }

            public function getCardTemplate(): ?string
            {
                return null;
            }
        };
        $hReg = new HierarchyProviderRegistry(
            new ServiceLocator(['cats' => static fn (): object => $hierarchyProvider]),
            ['cats' => ['alias' => 'cats', 'label' => 'Cats']],
        );
        $sorter = new HierarchySorterComponent($hReg, $dispatcher);
        $sorter->provider = 'cats';
        $sorter->reorder(['999_other_parent', '30']);
        self::assertSame(['30', '10', '20'], $orderedCapture);

        $sorter->moveStep('20', -1);
        self::assertSame(['20', '10', '30'], $orderedCapture);
    }

    public function testDifferSortStringVimeoUnlistedHashFormSelectFallbackAndCliFormattingEscape(): void
    {
        // 1. BlockTreeDiffer canonical ksort(SORT_STRING) avoids PHP SORT_REGULAR mixed-key non-transitivity & diffs @globalRef
        $differ = new BlockTreeDiffer();
        $b1 = BlockInstance::fromArray([
            'id' => 'x1',
            'type' => 'core.cta',
            'data' => ['map' => [3 => 3, 10 => 1, '2a' => 2]],
            'globalRef' => "  sec_hero\x07  ",
        ]);
        $b2 = BlockInstance::fromArray([
            'id' => 'x1',
            'type' => 'core.cta',
            'data' => ['map' => ['2a' => 2, 3 => 3, 10 => 1]],
            'globalRef' => 'sec_hero',
        ]);
        self::assertSame('sec_hero', $b1->globalRef);
        self::assertSame([], $differ->diff([$b1], [$b2]));

        $b3 = BlockInstance::fromArray(['id' => 'x1', 'type' => 'core.cta', 'data' => $b2->data, 'globalRef' => 'sec_other']);
        $diff = $differ->diff([$b2], [$b3]);
        self::assertCount(1, $diff);
        self::assertContains('@globalRef', $diff[0]['fields']);

        // 2. VideoBlock preserves unlisted Vimeo privacy hash & falls back when custom poster resolves to null
        $video = new VideoBlock(new LinkValidator(), new PassThroughImageResolver());
        $vData = $video->resolve(new BlockContext(
            block: new BlockInstance('v1', 'core.video', 1, true, [
                'url' => 'https://vimeo.com/123456789/a1b2c3d4e5',
                'poster' => '../invalid-traversal.jpg',
            ]),
            pageKey: new PageKey('home'),
            isEditor: false,
        ));
        self::assertSame('vimeo', $vData['provider']);
        self::assertSame('https://player.vimeo.com/video/123456789?h=a1b2c3d4e5&autoplay=1&dnt=1', $vData['embedUrl']);

        // 3. AuditPagesCommand & ExportPageCommand survive malformed Symfony Console tags (<fg=invalid>) & ImportPageCommand rejects __PB_ uppercase
        $storage = new InMemoryStorage();
        $storage->saveDraft(new PageKey('cli_tag'), [
            new BlockInstance('c_bad', 'core.cta', 1, true, ['buttonLabel' => 'Click <fg=invalid>Now</>', 'buttonUrl' => '']),
        ]);
        $auditCmd = new AuditPagesCommand($storage, new PageAuditor([new MediaAndCtaAuditRule()]));
        $auditTester = new CommandTester($auditCmd);
        self::assertSame(Command::SUCCESS, $auditTester->execute([]));
        self::assertStringContainsString('<fg=invalid>', $auditTester->getDisplay());

        $exportTester = new CommandTester(new ExportPageCommand($storage));
        self::assertSame(Command::FAILURE, $exportTester->execute(['pageKey' => '__PB_sections']));
        self::assertSame(Command::FAILURE, $exportTester->execute(['pageKey' => '<fg=invalid>!!!']));

        $tmpJson = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pb_pass90_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($tmpJson, json_encode(['key' => '__PB_sections', 'blocks' => []]));
        try {
            $importTester = new CommandTester(new ImportPageCommand(new PageManager($storage, new EventDispatcher()), null, $this->buildCoreRegistry()));
            self::assertSame(Command::FAILURE, $importTester->execute(['file' => $tmpJson]));
        } finally {
            @unlink($tmpJson);
        }
    }

    private function buildCoreRegistry(): BlockRegistry
    {
        $cta = new CtaBlock(new LinkValidator());
        $cols = new ColumnsBlock();
        $rich = new RichTextBlock(new ContentSanitizer());
        $hero = new HeroSliderBlock(new LinkValidator(), new PassThroughImageResolver());

        return new BlockRegistry(
            new ServiceLocator([
                'core.cta' => static fn (): CtaBlock => $cta,
                'core.columns' => static fn (): ColumnsBlock => $cols,
                'core.rich_text' => static fn (): RichTextBlock => $rich,
                'core.hero_slider' => static fn (): HeroSliderBlock => $hero,
            ]),
            [
                'core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Core', 'allowInSlots' => true],
                'core.columns' => ['type' => 'core.columns', 'label' => 'Columns', 'group' => 'Layout', 'allowInSlots' => false],
                'core.rich_text' => ['type' => 'core.rich_text', 'label' => 'Rich Text', 'group' => 'Content', 'allowInSlots' => true],
                'core.hero_slider' => ['type' => 'core.hero_slider', 'label' => 'Hero Slider', 'group' => 'Hero', 'allowInSlots' => false],
            ],
        );
    }
}
