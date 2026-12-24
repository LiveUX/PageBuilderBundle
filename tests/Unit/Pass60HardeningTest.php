<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Auditor\Rule\BlockIntegrityAuditRule;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Command\ImportPageCommand;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\DataCollector\PageBuilderDataCollector;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class Pass60HardeningTest extends TestCase
{
    public function testRenderSingleBlockSkipsAndDoesNotCacheInactiveBlockOnStorefront(): void
    {
        $blockHandler = new class extends AbstractPageBlock implements CacheableBlockInterface {
            public int $resolveCalls = 0;

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function resolve(BlockContext $context): array
            {
                ++$this->resolveCalls;

                return ['ok' => true];
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'simple.html.twig';
            }

            public function isCacheable(BlockContext $context): bool
            {
                return true;
            }

            public function getCacheTtl(BlockContext $context): int
            {
                return 300;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return [];
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator(['test.cached' => static fn (): object => $blockHandler]),
            ['test.cached' => ['type' => 'test.cached', 'label' => 'Cached', 'group' => 'Test']],
        );
        $twig = new Environment(new ArrayLoader(['simple.html.twig' => '<div>rendered</div>']));
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, $cache);

        $pageKey = new PageKey('p60_inactive');
        $inactive = new BlockInstance(id: 'b_off', type: 'test.cached', active: false);
        self::assertSame('', $renderer->renderSingleBlock($pageKey, $inactive, isEditor: false));
        self::assertSame(0, $blockHandler->resolveCalls);

        // Activating the block must render fresh (not from any inactive cache entry)
        $active = new BlockInstance(id: 'b_off', type: 'test.cached', active: true);
        self::assertSame('<div>rendered</div>', $renderer->renderSingleBlock($pageKey, $active, isEditor: false));
        self::assertSame(1, $blockHandler->resolveCalls);
    }

    public function testNonSlotContainerCacheableBlockIsNotCachedWhenSlotContainsUncacheableChild(): void
    {
        $nonSlotContainer = new class extends AbstractPageBlock implements CacheableBlockInterface {
            public int $resolveCalls = 0;

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function resolve(BlockContext $context): array
            {
                ++$this->resolveCalls;

                return [];
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'wrap.html.twig';
            }

            public function isCacheable(BlockContext $context): bool
            {
                return true;
            }

            public function getCacheTtl(BlockContext $context): int
            {
                return 300;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return [];
            }
        };

        $uncacheableChild = new FormBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'test.wrap' => static fn (): object => $nonSlotContainer,
                'core.form' => static fn (): object => $uncacheableChild,
            ]),
            [
                'test.wrap' => ['type' => 'test.wrap', 'label' => 'Wrap', 'group' => 'Test'],
                'core.form' => ['type' => 'core.form', 'label' => 'Form', 'group' => 'Test'],
            ],
        );
        $twig = new Environment(new ArrayLoader([
            'wrap.html.twig' => '<div>{{ slots.body|default("")|raw }}</div>',
            '@LiveUXPageBuilder/blocks/default/core/form.html.twig' => '<form>{{ block.id }}</form>',
        ]));
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, $cache);

        $tree = [
            new BlockInstance(
                id: 'w1',
                type: 'test.wrap',
                slots: ['body' => [new BlockInstance(id: 'f1', type: 'core.form')]],
            ),
        ];

        $key = new PageKey('p60_nonslot');
        $renderer->renderBlocks($key, $tree);
        $renderer->renderBlocks($key, $tree);

        self::assertSame(2, $nonSlotContainer->resolveCalls);
    }

    public function testDataCollectorIsolatesSubrequestsAndCapsRenderMetrics(): void
    {
        $cta = new CtaBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.cta' => static fn (): object => $cta]),
            ['core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Test']],
        );
        $twig = new Environment(new ArrayLoader([
            '@LiveUXPageBuilder/blocks/default/core/cta.html.twig' => '<div>{{ block.id }}</div>',
        ]));

        $requestStack = new RequestStack();
        $mainRequest = Request::create('/home');
        $subRequest = Request::create('/_fragment/nav');
        $requestStack->push($mainRequest);

        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, null, null, $requestStack);
        $pageKey = new PageKey('p60_metrics');

        $blocks = [];
        for ($i = 0; $i < 220; ++$i) {
            $blocks[] = new BlockInstance(id: 'cta_' . $i, type: 'core.cta', data: ['title' => 'Hi']);
        }
        $renderer->renderBlocks($pageKey, $blocks);

        $collector = new PageBuilderDataCollector($registry, new HierarchyProviderRegistry(new ServiceLocator([]), []), $renderer);

        $collector->collect($mainRequest, new Response());
        self::assertSame(220, $collector->getRenderedCount());
        self::assertCount(200, $collector->getRenderMetrics());

        $requestStack->push($subRequest);
        $collector->collect($subRequest, new Response());
        self::assertSame(0, $collector->getRenderedCount());
        self::assertSame([], $collector->getRenderMetrics());
    }

    public function testPublicInteractionRejectsFormInsideNonContainerOrUnknownSlotsAndPreserves190CharPageKey(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());

        $pageKey = new PageKey(
            code: str_repeat('a', 64),
            locale: str_repeat('b', 24),
            theme: str_repeat('c', 48),
            channel: str_repeat('d', 48),
        );
        self::assertSame(190, strlen($pageKey->toString()));

        $formBlock = new FormBlock();
        $ctaBlock = new CtaBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.cta' => static fn (): object => $ctaBlock,
                'core.form' => static fn (): object => $formBlock,
            ]),
            [
                'core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Test'],
                'core.form' => ['type' => 'core.form', 'label' => 'Form', 'group' => 'Test'],
            ],
        );

        $manager->saveDraft($pageKey, [
            new BlockInstance(
                id: 'cta_host',
                type: 'core.cta',
                slots: ['secret' => [new BlockInstance(id: 'hidden_form', type: 'core.form')]],
            ),
            new BlockInstance(
                id: 'unknown_host',
                type: 'removed.block',
                slots: ['a' => [new BlockInstance(id: 'ghost_form', type: 'core.form')]],
            ),
        ]);
        $manager->publish($pageKey);

        $dispatched = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(\LiveUX\PageBuilderBundle\Event\BlockInteractionEvent::class, static function (object $e) use (&$dispatched): void {
            $dispatched[] = $e;
        });

        $controller = new PublicInteractionController(
            pageManager: $manager,
            eventDispatcher: $dispatcher,
            trackingEnabled: true,
            blockRegistry: $registry,
            linkValidator: new LinkValidator(),
        );

        foreach (['hidden_form', 'ghost_form'] as $id) {
            $req = Request::create('/_page-builder/form/submit', 'POST', [
                '_pb_page' => $pageKey->toString(),
                '_pb_block' => $id,
            ]);
            $req->headers->set('Accept', 'application/json');
            $res = $controller->submitForm($req);
            self::assertSame(404, $res->getStatusCode());
        }

        $trackReq = Request::create(
            '/_page-builder/track',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'pageKey' => $pageKey->toString(),
                'blockId' => 'cta_host',
                'blockType' => 'core.cta',
                'action' => 'click',
            ], \JSON_THROW_ON_ERROR),
        );
        $trackRes = $controller->trackInteraction($trackReq);
        self::assertSame(204, $trackRes->getStatusCode());
        self::assertCount(1, $dispatched);
        self::assertSame($pageKey->toString(), $dispatched[0]->pageKey);
    }

    public function testImportPageCommandRejectsObjectWithoutBlocksAndPreservesExistingPage(): void
    {
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $key = new PageKey('p60_safe');
        $manager->saveDraft($key, [new BlockInstance(id: 'keep_me', type: 'core.cta', data: ['title' => 'Safe'])]);

        $tmp = sys_get_temp_dir() . '/pb_p60_invalid_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($tmp, json_encode(['key' => 'p60_safe', 'unrelated' => true], \JSON_THROW_ON_ERROR));

        try {
            $tester = new CommandTester(new ImportPageCommand($manager));
            $code = $tester->execute([
                'file' => $tmp,
                '--key' => 'p60_safe',
            ]);

            self::assertSame(Command::FAILURE, $code);
            $doc = $manager->load($key);
            self::assertNotNull($doc);
            self::assertCount(1, $doc->draftBlocks);
            self::assertSame('keep_me', $doc->draftBlocks[0]->id);
        } finally {
            @unlink($tmp);
        }
    }

    public function testBlockIntegrityAuditRuleUpgradesBlockBeforeAuditingLinks(): void
    {
        $upgradingBlock = new class extends AbstractPageBlock implements BlockUpgraderInterface {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addLink('url', 'URL');
            }

            public function upgrade(array $data, int $fromVersion): array
            {
                if ($fromVersion < 2 && isset($data['oldUrl'])) {
                    $data['url'] = $data['oldUrl'];
                }

                return $data;
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator(['test.upg' => static fn (): object => $upgradingBlock]),
            ['test.upg' => ['type' => 'test.upg', 'label' => 'Upgraded', 'group' => 'Test', 'schemaVersion' => 2]],
        );

        $rule = new BlockIntegrityAuditRule($registry, new LinkValidator());
        $issues = $rule->audit(new PageKey('p60_upg'), [
            new BlockInstance(
                id: 'b_v1',
                type: 'test.upg',
                schemaVersion: 1,
                data: ['oldUrl' => 'javascript:alert(1)'],
            ),
        ]);

        self::assertCount(1, $issues);
        self::assertSame(BlockIntegrityAuditRule::CODE_UNSAFE_LINK, $issues[0]->code);
    }

    public function testGetPageMetaWithPreviewDraftMarksPreviewResponse(): void
    {
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $key = new PageKey('p60_meta_preview');
        $manager->saveDraft($key, [], null, null, ['title' => 'Draft Title']);

        $registry = new BlockRegistry(new ServiceLocator([]), []);
        $twig = new Environment(new ArrayLoader([]));
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $requestStack = new RequestStack();
        $request = Request::create('/landing');
        $requestStack->push($request);
        $previewContext = new PreviewContext($requestStack, new \LiveUX\PageBuilderBundle\Service\PreviewTokenService('secret-for-test-only'));
        $ext = new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver(), null, $previewContext);

        $meta = $ext->getPageMeta('p60_meta_preview', previewDraft: true);
        self::assertSame('Draft Title', $meta['title'] ?? null);
        self::assertTrue($request->attributes->get(PreviewContext::REQUEST_ATTRIBUTE) === true);
    }

    public function testPreviewMethodsMarkPreviewResponseEvenWhenDocumentIsMissing(): void
    {
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $registry = new BlockRegistry(new ServiceLocator([]), []);
        $twig = new Environment(new ArrayLoader([]));
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $tokens = new \LiveUX\PageBuilderBundle\Service\PreviewTokenService('secret-for-test-only');

        $missingKey = new PageKey('unsaved_page');
        $validToken = $tokens->generateToken($missingKey);

        foreach ([
            static function (PageBuilderExtension $ext): void {
                self::assertSame('', $ext->renderPage('unsaved_page'));
            },
            static function (PageBuilderExtension $ext): void {
                self::assertFalse($ext->hasPublishedPage('unsaved_page'));
            },
            static function (PageBuilderExtension $ext): void {
                self::assertSame([], $ext->getPageMeta('unsaved_page'));
            },
        ] as $invoke) {
            $requestStack = new RequestStack();
            $req = Request::create('/landing', 'GET', [PreviewContext::QUERY_PARAM => $validToken]);
            $requestStack->push($req);
            $ext = new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver(), null, new PreviewContext($requestStack, $tokens));
            $invoke($ext);
            self::assertTrue($req->attributes->get(PreviewContext::REQUEST_ATTRIBUTE) === true);
        }

        // Direct previewDraft: true on hasPublishedPage() must also mark preview response
        $draftFlagStack = new RequestStack();
        $draftFlagReq = Request::create('/landing');
        $draftFlagStack->push($draftFlagReq);
        $manager->saveDraft($missingKey, [new BlockInstance(id: 'pub_only', type: 'core.cta')]);
        $manager->publish($missingKey);
        $manager->saveDraft($missingKey, []);
        $ext = new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver(), null, new PreviewContext($draftFlagStack, $tokens));
        self::assertFalse($ext->hasPublishedPage('unsaved_page', previewDraft: true));
        self::assertTrue($draftFlagReq->attributes->get(PreviewContext::REQUEST_ATTRIBUTE) === true);
    }

    public function testMissingMenuAuditRuleSkipsInactiveNavigationBlocks(): void
    {
        if (!interface_exists(\LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface::class)) {
            $this->markTestSkipped('MenuBuilderBundle not installed.');
        }

        $menuStorage = $this->createStub(\LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface::class);
        $menuStorage->method('find')->willReturn(null);

        $rule = new \LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MissingMenuAuditRule($menuStorage);
        $issues = $rule->audit(new PageKey('p60_menu'), [
            new BlockInstance(
                id: 'nav_off',
                type: \LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBlock::BLOCK_TYPE,
                active: false,
                data: ['menuCode' => 'deleted_menu'],
            ),
            new BlockInstance(
                id: 'nav_on',
                type: \LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBlock::BLOCK_TYPE,
                active: true,
                data: ['menuCode' => 'deleted_menu'],
            ),
        ]);

        self::assertCount(1, $issues);
        self::assertSame('nav_on', $issues[0]->blockId);
    }

    public function testSubmitFormAppliesDefaultFieldsWhenOmittedAndRejectsEmptyRenderedForm(): void
    {
        $dispatcher = new EventDispatcher();
        $received = [];
        $dispatcher->addListener(\LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent::class, static function (object $event) use (&$received): void {
            $received[] = $event;
        });

        $manager = new PageManager(new InMemoryStorage(), $dispatcher);
        $key = new PageKey('p68_form_defaults');
        $manager->saveDraft($key, [
            new BlockInstance(id: 'f_default', type: 'core.form', data: ['formName' => 'contact']),
            new BlockInstance(id: 'f_empty', type: 'core.form', data: ['formName' => 'empty', 'fields' => []]),
        ]);
        $manager->publish($key);

        $controller = new PublicInteractionController($manager, $dispatcher);

        // Missing required default fields -> 422
        $missingReq = Request::create('/_page-builder/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'f_default',
        ], [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(422, $controller->submitForm($missingReq)->getStatusCode());

        // Valid default fields -> 200 and all 3 values captured
        $okReq = Request::create('/_page-builder/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'f_default',
            'name' => 'Jane',
            'email' => 'jane@example.com',
            'message' => 'Hello',
        ], [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $controller->submitForm($okReq)->getStatusCode());
        self::assertCount(1, $received);
        self::assertSame(['name' => 'Jane', 'email' => 'jane@example.com', 'message' => 'Hello'], $received[0]->data);

        // Explicitly empty fields (unrendered on storefront) -> 404
        $emptyReq = Request::create('/_page-builder/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'f_empty',
        ], [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(404, $controller->submitForm($emptyReq)->getStatusCode());
        self::assertCount(1, $received);
    }

    public function testSubmitFormHonorsDefaultHeroTestAbCookieWhenExperimentKeyOmitted(): void
    {
        $dispatcher = new EventDispatcher();
        $manager = new PageManager(new InMemoryStorage(), $dispatcher);
        $key = new PageKey('p68_ab_default_key');
        $formB = new BlockInstance(id: 'fb', type: 'core.form', data: [
            'fields' => [['name' => 'msg', 'label' => 'Msg', 'type' => 'text', 'required' => true]],
        ]);
        $ab = new BlockInstance(id: 'ab1', type: 'core.ab_test', data: ['splitPercent' => 50], slots: ['b' => [$formB]]);
        $manager->saveDraft($key, [$ab]);
        $manager->publish($key);

        $controller = new PublicInteractionController($manager, $dispatcher);

        // Visitor pinned to variant 'a' via default 'pb_ab_hero_test' cookie cannot submit slot 'b' form
        $req = Request::create(
            '/_page-builder/form/submit',
            'POST',
            ['_pb_page' => $key->toString(), '_pb_block' => 'fb', 'msg' => 'Hi'],
            cookies: ['pb_ab_hero_test' => 'a'],
            server: ['HTTP_ACCEPT' => 'application/json'],
        );
        self::assertSame(404, $controller->submitForm($req)->getStatusCode());
    }

    public function testDbalReferencesTableHasPrimaryKeyAndHandlesInvalidUtf8Gracefully(): void
    {
        $conn = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new \LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage($conn, 'pb_p70_');
        $key = new PageKey('p70_utf8');
        $storage->saveDraft($key, [
            new BlockInstance(id: 'b1', type: 'core.cta', data: ['title' => "Bad \xC3\x28 UTF8"]),
        ]);

        $refTable = $conn->createSchemaManager()->introspectTable('pb_p70_references');
        self::assertTrue($refTable->hasColumn('id'));
        $pk = method_exists($refTable, 'getPrimaryKeyConstraint')
            ? $refTable->getPrimaryKeyConstraint()
            : $refTable->getPrimaryKey();
        self::assertNotNull($pk);

        $loaded = $storage->load($key);
        self::assertNotNull($loaded);
        self::assertCount(1, $loaded->draftBlocks);
        self::assertStringContainsString('UTF8', (string) ($loaded->draftBlocks[0]->data['title'] ?? ''));
    }

    public function testImportPageCommandRejectsExcessiveJsonNestingDepth(): void
    {
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $deepPayload = '{"key":"p70_deep","draftBlocks":[{"id":"b1","type":"unknown.x","data":'
            . str_repeat('{"a":', 60) . '1' . str_repeat('}', 60)
            . '}]}';
        $tmp = sys_get_temp_dir() . '/pb_p70_deep_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($tmp, $deepPayload);

        try {
            $tester = new CommandTester(new ImportPageCommand($manager));
            $code = $tester->execute(['file' => $tmp]);
            self::assertSame(Command::FAILURE, $code);
            self::assertNull($manager->load(new PageKey('p70_deep')));
        } finally {
            @unlink($tmp);
        }
    }

    public function testHierarchySorterReorderTrimsAndDeduplicatesIds(): void
    {
        $captured = null;
        $provider = new class($captured) implements \LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface {
            public function __construct(public mixed &$captured)
            {
            }

            public function getNodes(?string $parentId): array
            {
                return [];
            }

            public function getBreadcrumbs(?string $nodeId): array
            {
                return [];
            }

            public function reorder(?string $parentId, array $orderedIds): void
            {
                $this->captured = $orderedIds;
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

        $registry = new HierarchyProviderRegistry(
            new ServiceLocator(['cats' => static fn (): object => $provider]),
            ['cats' => ['alias' => 'cats', 'label' => 'Cats']],
        );
        $sorter = new \LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent($registry, new EventDispatcher());
        $sorter->provider = 'cats';

        $sorter->reorder(['   ', ' 1 ', '1', '2', ' 2 ']);
        self::assertSame(['1', '2'], $captured);
    }

    public function testExportCommandAndFaqBlockSurviveInvalidUtf8Bytes(): void
    {
        $storage = new InMemoryStorage();
        $key = new PageKey('p71_utf8');
        $storage->saveDraft($key, [
            new BlockInstance(id: 'f1', type: 'core.faq', data: [
                'items' => [['question' => "Q \xC3\x28 ?", 'answer' => 'A']],
            ]),
        ]);

        $tester = new CommandTester(new \LiveUX\PageBuilderBundle\Command\ExportPageCommand($storage));
        self::assertSame(Command::SUCCESS, $tester->execute(['pageKey' => 'p71_utf8']));
        self::assertStringContainsString('p71_utf8', $tester->getDisplay());

        $faq = new \LiveUX\PageBuilderBundle\Block\Core\FaqBlock();
        $resolved = $faq->resolve(new BlockContext(
            pageKey: $key,
            block: new BlockInstance(id: 'f1', type: 'core.faq', data: [
                'items' => [['question' => "Q \xC3\x28 ?", 'answer' => 'Answer']],
            ]),
            isEditor: false,
        ));
        self::assertIsString($resolved['jsonLd']);
        self::assertStringContainsString('FAQPage', $resolved['jsonLd']);
    }

    public function testImportPageCommandReportsClearMessageOnScalarJson(): void
    {
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $tmp = sys_get_temp_dir() . '/pb_p71_scalar_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($tmp, '123');

        try {
            $tester = new CommandTester(new ImportPageCommand($manager));
            self::assertSame(Command::FAILURE, $tester->execute(['file' => $tmp]));
            self::assertStringContainsString('expected a JSON object or array', $tester->getDisplay());
            self::assertStringNotContainsString('No error', $tester->getDisplay());
        } finally {
            @unlink($tmp);
        }
    }

    public function testHierarchySorterRejectsEmptyNodeIdOnVisibilityAndCoverUpdate(): void
    {
        $toggled = [];
        $covers = [];
        $provider = new class($toggled, $covers) implements \LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface {
            public function __construct(public array &$toggled, public array &$covers)
            {
            }

            public function getNodes(?string $parentId): array
            {
                return [];
            }

            public function getBreadcrumbs(?string $nodeId): array
            {
                return [];
            }

            public function reorder(?string $parentId, array $orderedIds): void
            {
            }

            public function moveNode(string $nodeId, ?string $newParentId, int $position): void
            {
            }

            public function toggleVisibility(string $nodeId, bool $visible): void
            {
                $this->toggled[] = $nodeId;
            }

            public function updateCoverImage(string $nodeId, ?string $imagePath): void
            {
                $this->covers[] = $nodeId;
            }

            public function getCardTemplate(): ?string
            {
                return null;
            }
        };

        $registry = new HierarchyProviderRegistry(
            new ServiceLocator(['cats' => static fn (): object => $provider]),
            ['cats' => ['alias' => 'cats', 'label' => 'Cats', 'supportsCoverEdit' => true]],
        );
        $sorter = new \LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent($registry, new EventDispatcher());
        $sorter->provider = 'cats';

        $sorter->toggleVisibility('   ', true);
        $sorter->toggleVisibility(' 42 ', false);
        $sorter->updateCoverImage('   ', '/img/a.jpg');
        $sorter->updateCoverImage(' 42 ', '/img/a.jpg');

        self::assertSame(['42'], $toggled);
        self::assertSame(['42'], $covers);
    }

    public function testSubmitFormMatchesBlockSchemaDefaultsOnNullFieldsAndNullExperimentKey(): void
    {
        $storage = new InMemoryStorage();
        $key = new PageKey('p71_nulls');
        $storage->saveDraft($key, [
            new BlockInstance(
                id: 'ab_null',
                type: 'core.ab_test',
                data: ['experimentKey' => null, 'splitPercent' => 50],
                slots: [
                    'a' => [new BlockInstance(id: 'form_null', type: 'core.form', data: ['fields' => null])],
                    'b' => [],
                ],
            ),
        ]);
        $storage->publish($key);

        $dispatcher = new EventDispatcher();
        $manager = new PageManager($storage, $dispatcher);
        $controller = new PublicInteractionController($manager, $dispatcher);

        $reqBlocked = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p71_nulls',
            '_pb_block' => 'form_null',
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'message' => 'Merhaba',
        ], ['pb_ab_hero_test' => 'b'], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(404, $controller->submitForm($reqBlocked)->getStatusCode());

        $reqAllowed = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p71_nulls',
            '_pb_block' => 'form_null',
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'message' => 'Merhaba',
        ], ['pb_ab_hero_test' => 'a'], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(200, $controller->submitForm($reqAllowed)->getStatusCode());
    }

    public function testHierarchySorterCapsAndNormalizesParentAndItemIds(): void
    {
        $capturedReorderParent = 'unset';
        $capturedReorderIds = [];
        $capturedMove = null;
        $provider = new class($capturedReorderParent, $capturedReorderIds, $capturedMove) implements \LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface {
            public function __construct(
                public ?string &$capturedReorderParent,
                public array &$capturedReorderIds,
                public mixed &$capturedMove,
            ) {
            }

            public function getNodes(?string $parentId): array
            {
                return [];
            }

            public function getBreadcrumbs(?string $nodeId): array
            {
                return [];
            }

            public function reorder(?string $parentId, array $orderedIds): void
            {
                $this->capturedReorderParent = $parentId;
                $this->capturedReorderIds = $orderedIds;
            }

            public function moveNode(string $nodeId, ?string $newParentId, int $position): void
            {
                $this->capturedMove = [$nodeId, $newParentId, $position];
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

        $registry = new HierarchyProviderRegistry(
            new ServiceLocator(['cats' => static fn (): object => $provider]),
            ['cats' => ['alias' => 'cats', 'label' => 'Cats', 'supportsReparenting' => true]],
        );
        $sorter = new \LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent($registry, new EventDispatcher());
        $sorter->provider = 'cats';
        $sorter->parentId = '   ';

        $overlong = str_repeat('a', 200);
        $sorter->reorder([$overlong]);
        self::assertNull($capturedReorderParent);
        self::assertSame([str_repeat('a', 128)], $capturedReorderIds);

        $sorter->moveNode(str_repeat('b', 180), str_repeat('c', 180), 2);
        self::assertSame([str_repeat('b', 128), str_repeat('c', 128), 2], $capturedMove);
    }

    public function testPageMetaCleanTextPreservesValueWithInvalidUtf8Byte(): void
    {
        $meta = \LiveUX\PageBuilderBundle\Model\PageMeta::normalize([
            'title' => "Promo \xC3\x28 Title\nLine2",
        ]);
        self::assertArrayHasKey('title', $meta);
        self::assertStringContainsString('Promo', $meta['title']);
        self::assertStringContainsString('Title Line2', $meta['title']);
    }

    public function testMediaAuditRuleRecognizesMobileOnlyImageBannerAndFlagsMissingAlt(): void
    {
        $rule = new \LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule();
        $blocks = [
            new BlockInstance(id: 'img_m', type: 'core.image_banner', data: [
                'desktopImage' => '',
                'mobileImage' => '/uploads/mobile.jpg',
                'alt' => '',
                'caption' => '',
            ]),
        ];

        $issues = $rule->audit(new PageKey('p72_mobile_banner'), $blocks);
        $codes = array_map(static fn ($i): string => $i->code, $issues);
        self::assertNotContains(\LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule::CODE_EMPTY_BLOCK, $codes);
        self::assertContains(\LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule::CODE_MISSING_ALT, $codes);
    }

    public function testSubmitFormNonAjaxRedirectSetsNoStoreAndNosniffHeaders(): void
    {
        $storage = new InMemoryStorage();
        $key = new PageKey('p72_redir');
        $storage->saveDraft($key, [
            new BlockInstance(id: 'f_redir', type: 'core.form', data: []),
        ]);
        $storage->publish($key);

        $dispatcher = new EventDispatcher();
        $controller = new PublicInteractionController(new PageManager($storage, $dispatcher), $dispatcher);
        $request = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p72_redir',
            '_pb_block' => 'f_redir',
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'message' => 'Selam',
        ], [], [], ['HTTP_REFERER' => '/iletisim']);

        $response = $controller->submitForm($request);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testMediaAuditRuleFlagsDuplicateDefaultAbTestKeysAndAllInactiveHeroSlides(): void
    {
        $rule = new \LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule();
        $blocks = [
            new BlockInstance(id: 'ab1', type: 'core.ab_test', data: []),
            new BlockInstance(id: 'ab2', type: 'core.ab_test', data: ['experimentKey' => null]),
            new BlockInstance(id: 'hero_off', type: 'core.hero_slider', data: [
                'slides' => [
                    ['active' => false, 'title' => 'Hidden Slide'],
                ],
            ]),
        ];

        $issues = $rule->audit(new PageKey('p73_audit'), $blocks);
        $codes = array_map(static fn ($i): string => $i->code, $issues);
        self::assertContains(\LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule::CODE_DUPLICATE_AB_KEY, $codes);
        self::assertContains(\LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule::CODE_EMPTY_BLOCK, $codes);
    }

    public function testPublishNoteIsCappedAt255CharsInJsonAndInMemoryStorages(): void
    {
        $longNote = str_repeat('N', 400);
        $key = new PageKey('p73_note');

        $mem = new InMemoryStorage();
        $mem->saveDraft($key, []);
        $mem->publish($key, 'tester', $longNote);
        $memRevs = $mem->listRevisions($key);
        self::assertCount(1, $memRevs);
        self::assertSame(255, mb_strlen($memRevs[0]->note));

        $dir = sys_get_temp_dir() . '/pb_p73_note_' . bin2hex(random_bytes(4));
        mkdir($dir, 0o777, true);
        try {
            $json = new \LiveUX\PageBuilderBundle\Storage\JsonFileStorage($dir);
            $json->saveDraft($key, []);
            $json->publish($key, 'tester', $longNote);
            $jsonRevs = $json->listRevisions($key);
            self::assertCount(1, $jsonRevs);
            self::assertSame(255, mb_strlen($jsonRevs[0]->note));
        } finally {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                if ($file->isDir()) {
                    @rmdir($file->getPathname());
                } else {
                    @unlink($file->getPathname());
                }
            }
            @rmdir($dir);
        }
    }

    public function testHierarchySorterRejectsOverlongCoverImagePath(): void
    {
        $savedPath = 'unset';
        $provider = new class($savedPath) implements \LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface {
            public function __construct(public ?string &$savedPath)
            {
            }

            public function getNodes(?string $parentId): array
            {
                return [];
            }

            public function getBreadcrumbs(?string $nodeId): array
            {
                return [];
            }

            public function reorder(?string $parentId, array $orderedIds): void
            {
            }

            public function moveNode(string $nodeId, ?string $newParentId, int $position): void
            {
            }

            public function toggleVisibility(string $nodeId, bool $visible): void
            {
            }

            public function updateCoverImage(string $nodeId, ?string $imagePath): void
            {
                $this->savedPath = $imagePath;
            }

            public function getCardTemplate(): ?string
            {
                return null;
            }
        };

        $registry = new HierarchyProviderRegistry(
            new ServiceLocator(['cats' => static fn (): object => $provider]),
            ['cats' => ['alias' => 'cats', 'label' => 'Cats', 'supportsCoverEdit' => true]],
        );
        $sorter = new \LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent($registry, new EventDispatcher());
        $sorter->provider = 'cats';
        $sorter->updateCoverImage('7', '/' . str_repeat('x', 2050) . '.jpg');

        self::assertNull($savedPath);
    }

    public function testPageEditorBoundsWritableSelectedAndRevisionIds(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $blocks = new BlockRegistry(new ServiceLocator([]), []);
        $twig = new Environment(new ArrayLoader([]));
        $renderer = new PageRenderer($blocks, new DefaultTemplateResolver($twig), $twig);
        $editor = new \LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent(
            $manager,
            $blocks,
            $renderer,
            new \LiveUX\PageBuilderBundle\Auditor\PageAuditor([]),
        );

        $editor->selectedBlockId = str_repeat('s', 120);
        $editor->comparingRevisionId = str_repeat('r', 120);
        $editor->guardReRender();

        self::assertSame(str_repeat('s', 64), $editor->selectedBlockId);
        self::assertSame(str_repeat('r', 64), $editor->comparingRevisionId);

        $editor->selectBlock('   ');
        self::assertNull($editor->selectedBlockId);
        $editor->compareRevision('   ');
        self::assertNull($editor->comparingRevisionId);
    }

    public function testNonFiniteFloatsAndWhitespaceIdsAreSanitizedAcrossModelSchemaAndPicker(): void
    {
        $decoded = json_decode('{"id":"   ","type":"unknown.x","data":{"x":1e309,"nested":[-1e309,42]},"style":{"padding":1e309}}', true, 48, JSON_THROW_ON_ERROR);
        $block = BlockInstance::fromArray($decoded);

        self::assertStringStartsWith('blk_', $block->id);
        self::assertNull($block->data['x']);
        self::assertSame([null, 42], $block->data['nested']);
        self::assertSame([], $block->style);
        self::assertNull(BlockInstance::sanitizeStyleValue(INF));
        self::assertNull(BlockInstance::sanitizeStyleValue(NAN));
        self::assertIsString(json_encode($block->toArray(), JSON_THROW_ON_ERROR));

        $schema = BlockSchema::create()
            ->addNumber('percent', 'Percent', 50, 0, 100)
            ->addText('label', 'Label', 'fallback')
            ->addSelect('mode', 'Mode', ['a' => 'A'], 'a')
            ->addEntityPicker('items', 'Items', 'cats', true);

        $sanitized = $schema->sanitizeData([
            'percent' => INF,
            'label' => NAN,
            'mode' => INF,
            'items' => [INF, NAN, '42', 7],
        ]);
        self::assertSame(50, $sanitized['percent']);
        self::assertSame('fallback', $sanitized['label']);
        self::assertSame('a', $sanitized['mode']);
        self::assertSame(['42', '7'], $sanitized['items']);

        $clamped = $schema->sanitizeData(['percent' => 1e300]);
        self::assertSame(100, $clamped['percent']);

        self::assertSame(['42', '7'], \LiveUX\PageBuilderBundle\Registry\EntityPickerRegistry::sanitizeIds([INF, -INF, NAN, '42', 7]));
    }

    public function testPageScheduleFromArrayRejectsEmptyRelativeAndImpossibleDates(): void
    {
        self::assertNull(\LiveUX\PageBuilderBundle\Model\PageSchedule::fromArray(['publishAt' => '', 'blocks' => []]));
        self::assertNull(\LiveUX\PageBuilderBundle\Model\PageSchedule::fromArray(['publishAt' => '   ', 'blocks' => []]));
        self::assertNull(\LiveUX\PageBuilderBundle\Model\PageSchedule::fromArray(['publishAt' => 'now', 'blocks' => []]));
        self::assertNull(\LiveUX\PageBuilderBundle\Model\PageSchedule::fromArray(['publishAt' => '-1 day', 'blocks' => []]));
        self::assertNull(\LiveUX\PageBuilderBundle\Model\PageSchedule::fromArray(['publishAt' => '2026-02-31T10:00:00+00:00', 'blocks' => []]));

        $valid = \LiveUX\PageBuilderBundle\Model\PageSchedule::fromArray([
            'publishAt' => '2030-05-15T12:00:00+03:00',
            'blocks' => [],
        ]);
        self::assertNotNull($valid);
        self::assertSame('2030-05-15', $valid->publishAt->format('Y-m-d'));
    }

    public function testWarmFragmentCacheHitSkipsDuplicateSubtreeMetaTraversal(): void
    {
        $childHandler = new class extends AbstractPageBlock implements CacheableBlockInterface {
            public int $ttlLookups = 0;

            public function getType(): string
            {
                return 'test.p75_child';
            }

            public function getLabel(): string
            {
                return 'Child';
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function getTemplate(BlockContext $context): string
            {
                return 'child.html.twig';
            }

            public function isCacheable(BlockContext $context): bool
            {
                return true;
            }

            public function getCacheTtl(BlockContext $context): ?int
            {
                ++$this->ttlLookups;

                return 300;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return [];
            }

            public function getCacheVaryKey(BlockContext $context): string
            {
                return '';
            }
        };

        $parentHandler = new class extends AbstractPageBlock implements CacheableBlockInterface {
            public function getType(): string
            {
                return 'test.p75_parent';
            }

            public function getLabel(): string
            {
                return 'Parent';
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function getTemplate(BlockContext $context): string
            {
                return 'parent.html.twig';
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
                return '';
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator([
                'test.p75_parent' => static fn (): object => $parentHandler,
                'test.p75_child' => static fn (): object => $childHandler,
            ]),
            [
                'test.p75_parent' => ['type' => 'test.p75_parent', 'label' => 'Parent', 'group' => 'Test'],
                'test.p75_child' => ['type' => 'test.p75_child', 'label' => 'Child', 'group' => 'Test'],
            ],
        );
        $twig = new Environment(new ArrayLoader([
            'parent.html.twig' => '<div class="parent">{{ slots.body|default("")|raw }}</div>',
            'child.html.twig' => '<span>child</span>',
        ]));
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, cache: $cache);

        $blocks = [
            new BlockInstance(
                id: 'p1',
                type: 'test.p75_parent',
                slots: ['body' => [new BlockInstance(id: 'c1', type: 'test.p75_child')]],
            ),
        ];
        $key = new PageKey('p75_warm');

        // Prime cache
        $first = $renderer->renderBlocks($key, $blocks, false);
        self::assertStringContainsString('<span>child</span>', $first);

        // Reset counter and render again on warm cache hit
        $childHandler->ttlLookups = 0;
        $renderer->reset();
        $second = $renderer->renderBlocks($key, $blocks, false);
        self::assertSame($first, $second);
        self::assertSame(1, $childHandler->ttlLookups);
    }

    public function testPageDocumentRejectsRelativeAndImpossibleDates(): void
    {
        $doc = \LiveUX\PageBuilderBundle\Model\PageDocument::fromArray([
            'key' => 'p76_dates',
            'updatedAt' => 'now',
            'publishedAt' => '2026-02-31T10:00:00+00:00',
        ]);
        self::assertNull($doc->updatedAt);
        self::assertNull($doc->publishedAt);

        $valid = \LiveUX\PageBuilderBundle\Model\PageDocument::fromArray([
            'key' => 'p76_dates',
            'updatedAt' => '2030-06-15T09:30:00+00:00',
            'publishedAt' => '2030-06-15T10:00:00+00:00',
        ]);
        self::assertNotNull($valid->updatedAt);
        self::assertNotNull($valid->publishedAt);
    }

    public function testSubmitFormClampsLargeFiniteSplitPercentAndFallsBackOnOverflowString(): void
    {
        $storage = new InMemoryStorage();
        $key = new PageKey('p76_split');
        $storage->saveDraft($key, [
            new BlockInstance(
                id: 'ab_big',
                type: 'core.ab_test',
                data: ['experimentKey' => 'big_exp', 'splitPercent' => 1e300],
                slots: [
                    'a' => [new BlockInstance(id: 'form_a', type: 'core.form', data: [])],
                    'b' => [new BlockInstance(id: 'form_b', type: 'core.form', data: [])],
                ],
            ),
        ]);
        $storage->publish($key);

        $dispatcher = new EventDispatcher();
        $controller = new PublicInteractionController(new PageManager($storage, $dispatcher), $dispatcher);

        // 1e300 clamps to 100 => only slot 'b' is active
        $reqA = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p76_split',
            '_pb_block' => 'form_a',
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'message' => 'Test',
        ], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(404, $controller->submitForm($reqA)->getStatusCode());

        $reqB = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p76_split',
            '_pb_block' => 'form_b',
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'message' => 'Test',
        ], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(200, $controller->submitForm($reqB)->getStatusCode());
    }

    public function testAuditRuleReferenceExtractorAndHierarchyRejectBooleansAndNonFiniteFloats(): void
    {
        $rule = new \LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule();
        $issues = $rule->audit(new PageKey('p76_bools'), [
            new BlockInstance(id: 'img_b', type: 'core.image_banner', data: [
                'desktopImage' => '/uploads/a.jpg',
                'alt' => true,
                'caption' => false,
            ]),
        ]);
        $codes = array_map(static fn ($i): string => $i->code, $issues);
        self::assertContains(\LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule::CODE_MISSING_ALT, $codes);

        $pickerBlock = new class extends AbstractPageBlock {
            public function getType(): string
            {
                return 'test.p76_ref';
            }

            public function getLabel(): string
            {
                return 'Ref';
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addEntityPicker('items', 'Items', 'product', true);
            }
        };
        $registry = new BlockRegistry(
            new ServiceLocator(['test.p76_ref' => static fn (): object => $pickerBlock]),
            ['test.p76_ref' => ['type' => 'test.p76_ref', 'label' => 'Ref', 'group' => 'Test']],
        );
        $extractor = new \LiveUX\PageBuilderBundle\Storage\ReferenceExtractor($registry);
        $usages = $extractor->extract('p76_refs', 'draft', [
            new BlockInstance(id: 'r1', type: 'test.p76_ref', data: ['items' => [true, false, INF, NAN, '42']]),
        ]);
        self::assertCount(1, $usages);
        self::assertSame('42', $usages[0]->refId);
    }

    public function testJsonFileStorageSurvivesCorruptedArrayTypedRevisionEntries(): void
    {
        $dir = sys_get_temp_dir() . '/pb_p76_rev_' . bin2hex(random_bytes(4));
        mkdir($dir, 0o777, true);
        try {
            $storage = new \LiveUX\PageBuilderBundle\Storage\JsonFileStorage($dir);
            $key = new PageKey('p76_corrupt');
            $storage->saveDraft($key, []);
            $storage->publish($key, 'tester', 'ok');

            $revFiles = glob($dir . '/revisions/*.json') ?: [];
            self::assertNotEmpty($revFiles);
            file_put_contents($revFiles[0], json_encode([
                ['id' => ['bad'], 'version' => ['bad'], 'createdAt' => ['bad'], 'note' => ['bad'], 'blocks' => []],
                ['id' => 'rev_good', 'version' => 2, 'createdAt' => '2030-01-01T00:00:00+00:00', 'note' => 'fine', 'blocks' => []],
            ], JSON_THROW_ON_ERROR));

            $revs = $storage->listRevisions($key);
            self::assertCount(2, $revs);
            self::assertSame('', $revs[0]->id);
            self::assertSame(1, $revs[0]->version);
            self::assertSame('', $revs[0]->note);

            $found = $storage->findRevision($key, 'rev_good');
            self::assertNotNull($found);
            self::assertSame('fine', $found->note);
        } finally {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $file) {
                if ($file->isDir()) {
                    @rmdir($file->getPathname());
                } else {
                    @unlink($file->getPathname());
                }
            }
            @rmdir($dir);
        }
    }

    public function testDbalStorageSurvivesZeroEmptyAndMalformedDbTimestamps(): void
    {
        $conn = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new \LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage($conn, 'pb_p77_');
        $key = new PageKey('p77_dates');
        $storage->saveDraft($key, []);
        $storage->publish($key, 'tester', 'v1');

        $conn->executeStatement(
            "UPDATE pb_p77_pages SET updated_at = '0000-00-00 00:00:00', published_at = 'not-a-date' WHERE page_key = :k",
            ['k' => $key->toString()],
        );
        $conn->executeStatement(
            "UPDATE pb_p77_revisions SET created_at = '' WHERE page_key = :k",
            ['k' => $key->toString()],
        );

        $doc = $storage->load($key);
        self::assertNotNull($doc);
        self::assertNull($doc->updatedAt);
        self::assertNull($doc->publishedAt);

        $revs = $storage->listRevisions($key);
        self::assertCount(1, $revs);
        self::assertInstanceOf(\DateTimeImmutable::class, $revs[0]->createdAt);
        self::assertNotNull($storage->findRevision($key, $revs[0]->id));
    }

    public function testFormBlockSubmitControllerAndStyleRejectBooleansAndNonFiniteFloats(): void
    {
        self::assertNull(BlockInstance::sanitizeStyleValue(true));
        self::assertNull(BlockInstance::sanitizeStyleValue(false));

        $fields = FormBlock::normalizeFields([
            ['name' => true, 'label' => true, 'type' => 'select', 'options' => true, 'placeholder' => INF],
            ['name' => 'email', 'label' => true, 'type' => 'email', 'placeholder' => NAN],
        ]);
        self::assertCount(1, $fields);
        self::assertSame('email', $fields[0]['name']);
        self::assertSame('Email', $fields[0]['label']);
        self::assertSame('', $fields[0]['placeholder']);

        $storage = new InMemoryStorage();
        $key = new PageKey('p77_form_bool');
        $storage->saveDraft($key, [
            new BlockInstance(id: 'fb1', type: 'core.form', data: [
                'formName' => true,
                'successMessage' => true,
            ]),
        ]);
        $storage->publish($key);

        $capturedFormName = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            \LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent::class,
            static function (\LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent $e) use (&$capturedFormName): void {
                $capturedFormName = $e->formName;
                $e->handled = true;
            },
        );
        $controller = new PublicInteractionController(new PageManager($storage, $dispatcher), $dispatcher);
        $req = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p77_form_bool',
            '_pb_block' => 'fb1',
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'message' => 'Selam',
        ], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        $resp = $controller->submitForm($req);
        self::assertSame(200, $resp->getStatusCode());
        self::assertSame('contact', $capturedFormName);
        self::assertStringContainsString('Thank you!', (string) $resp->getContent());
    }

    public function testUpgradedSlotContainerWorksInFormSubmissionAndAuditRules(): void
    {
        $upgradableContainer = new class extends AbstractPageBlock implements \LiveUX\PageBuilderBundle\Contract\SlotContainerInterface, BlockUpgraderInterface {
            public function getType(): string
            {
                return 'test.p79_cols';
            }

            public function getLabel(): string
            {
                return 'Upgradable Cols';
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function upgrade(array $data, int $fromVersion): array
            {
                if (($data['legacyThree'] ?? false) === true) {
                    $data['cols'] = 3;
                }

                return $data;
            }

            public function getSlotDefinitions(BlockInstance $block): array
            {
                $slots = ['left' => 'Left'];
                if (($block->data['cols'] ?? 1) === 3) {
                    $slots['third'] = 'Third';
                }

                return $slots;
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator([
                'test.p79_cols' => static fn (): object => $upgradableContainer,
                'core.form' => static fn (): object => new FormBlock(),
            ]),
            [
                'test.p79_cols' => ['type' => 'test.p79_cols', 'label' => 'Cols', 'group' => 'Test', 'schemaVersion' => 2],
                'core.form' => ['type' => 'core.form', 'label' => 'Form', 'group' => 'Core'],
            ],
        );

        $blocks = [
            new BlockInstance(
                id: 'c_v1',
                type: 'test.p79_cols',
                schemaVersion: 1,
                data: ['legacyThree' => true],
                slots: [
                    'third' => [
                        new BlockInstance(id: 'f_third', type: 'core.form', data: []),
                        new BlockInstance(id: 'img_third', type: 'core.image_banner', data: ['desktopImage' => '/a.jpg', 'alt' => '']),
                        new BlockInstance(id: 'ghost_third', type: 'core.cta', data: ['title' => 'Hi'], visibility: ['desktop' => false, 'mobile' => false]),
                    ],
                ],
            ),
        ];

        $storage = new InMemoryStorage();
        $key = new PageKey('p79_upgrade');
        $storage->saveDraft($key, $blocks);
        $storage->publish($key);

        $dispatcher = new EventDispatcher();
        $controller = new PublicInteractionController(
            pageManager: new PageManager($storage, $dispatcher),
            eventDispatcher: $dispatcher,
            blockRegistry: $registry,
        );
        $req = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p79_upgrade',
            '_pb_block' => 'f_third',
            'name' => 'Ali',
            'email' => 'ali@example.com',
            'message' => 'Selam',
        ], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(200, $controller->submitForm($req)->getStatusCode());

        $mediaRule = new \LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule($registry);
        $mediaCodes = array_map(static fn ($i): string => $i->code, $mediaRule->audit($key, $blocks));
        self::assertContains(\LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule::CODE_MISSING_ALT, $mediaCodes);

        $schedRule = new \LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule(null, $registry);
        $schedCodes = array_map(static fn ($i): string => $i->code, $schedRule->audit($key, $blocks));
        self::assertContains(\LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule::CODE_GHOST_DEVICE, $schedCodes);
    }

    public function testGeneratePreviewLinkPreservesUrlFragmentAndCatchesEmptySecret(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $blocks = new BlockRegistry(new ServiceLocator([]), []);
        $twig = new Environment(new ArrayLoader([]));
        $renderer = new PageRenderer($blocks, new DefaultTemplateResolver($twig), $twig);

        $urlResolver = new class implements \LiveUX\PageBuilderBundle\Contract\PreviewUrlResolverInterface {
            public string $url = '/landing#promo';

            public function resolvePageUrl(PageKey $pageKey): ?string
            {
                return $this->url;
            }
        };

        $editor = new \LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent(
            $manager,
            $blocks,
            $renderer,
            new \LiveUX\PageBuilderBundle\Auditor\PageAuditor([]),
            previewTokens: new \LiveUX\PageBuilderBundle\Service\PreviewTokenService('test-secret-key'),
            previewUrlResolver: $urlResolver,
        );
        $editor->generatePreviewLink();
        self::assertNotNull($editor->previewUrl);
        self::assertMatchesRegularExpression('~^/landing\?pb_preview=[^#]+#promo$~', $editor->previewUrl);

        $urlResolver->url = '/sale?ref=1#hero';
        $editor->generatePreviewLink();
        self::assertMatchesRegularExpression('~^/sale\?ref=1&pb_preview=[^#]+#hero$~', (string) $editor->previewUrl);

        $editorEmptySecret = new \LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent(
            $manager,
            $blocks,
            $renderer,
            new \LiveUX\PageBuilderBundle\Auditor\PageAuditor([]),
            previewTokens: new \LiveUX\PageBuilderBundle\Service\PreviewTokenService(''),
            previewUrlResolver: $urlResolver,
        );
        $editorEmptySecret->generatePreviewLink();
        self::assertNull($editorEmptySecret->previewUrl);
        self::assertNotNull($editorEmptySecret->errorMessage);
        self::assertStringContainsString('secret', strtolower($editorEmptySecret->errorMessage));
    }

    public function testScheduleAuditFixLeavesOrphanSlotChildrenUntouched(): void
    {
        $colsBlock = new \LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.columns' => static fn (): object => $colsBlock]),
            ['core.columns' => ['type' => 'core.columns', 'label' => 'Columns', 'group' => 'Layout']],
        );
        $rule = new \LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule(null, $registry);

        $blocks = [
            new BlockInstance(
                id: 'col1',
                type: 'core.columns',
                data: ['ratio' => '50-50'],
                slots: [
                    'left' => [new BlockInstance(id: 'left_ghost', type: 'core.cta', visibility: ['desktop' => false, 'mobile' => false])],
                    'third' => [new BlockInstance(id: 'orphan_ghost', type: 'core.cta', visibility: ['desktop' => false, 'mobile' => false])],
                ],
            ),
        ];

        $fixed = $rule->fix(new PageKey('p80_orphan'), $blocks, \LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule::CODE_GHOST_DEVICE);
        self::assertTrue($fixed[0]->slots['left'][0]->visibility['desktop']);
        self::assertFalse($fixed[0]->slots['third'][0]->visibility['desktop']);
        self::assertFalse($fixed[0]->slots['third'][0]->visibility['mobile']);
    }

    public function testDuplicateBlockUpgradesV1ContainerBeforeSanitizingSlots(): void
    {
        $upgradable = new class extends AbstractPageBlock implements \LiveUX\PageBuilderBundle\Contract\SlotContainerInterface, BlockUpgraderInterface {
            public function getType(): string
            {
                return 'test.p80_cols';
            }

            public function getLabel(): string
            {
                return 'Cols';
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addNumber('cols', 'Cols', 1, 1, 3);
            }

            public function upgrade(array $data, int $fromVersion): array
            {
                if (($data['legacyThree'] ?? false) === true) {
                    $data['cols'] = 3;
                }

                return $data;
            }

            public function getSlotDefinitions(BlockInstance $block): array
            {
                return ($block->schemaVersion >= 2 && ($block->data['cols'] ?? 1) === 3)
                    ? ['left' => 'Left', 'third' => 'Third']
                    : ['left' => 'Left'];
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator(['test.p80_cols' => static fn (): object => $upgradable]),
            ['test.p80_cols' => ['type' => 'test.p80_cols', 'label' => 'Cols', 'group' => 'Test', 'schemaVersion' => 2]],
        );
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $twig = new Environment(new ArrayLoader([]));
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $editor = new \LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent(
            $manager,
            $registry,
            $renderer,
            new \LiveUX\PageBuilderBundle\Auditor\PageAuditor([]),
        );

        // Simulate an already-mounted v1 block in LiveComponent state
        $editor->blocksJson = json_encode([
            [
                'id' => 'v1_blk',
                'type' => 'test.p80_cols',
                'v' => 1,
                'active' => true,
                'data' => ['legacyThree' => true],
                'slots' => [
                    'third' => [
                        ['id' => 'child_1', 'type' => 'core.cta', 'v' => 1, 'active' => true, 'data' => ['title' => 'Kept']],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $editor->duplicateBlock('v1_blk');
        $instances = $editor->getBlockInstances();
        self::assertCount(2, $instances);
        self::assertSame(2, $instances[1]->schemaVersion);
        self::assertSame(3, $instances[1]->data['cols']);
        self::assertCount(1, $instances[1]->slots['third'] ?? []);
    }

    public function testPreviewLinkRejectsNonNavigableSchemesAndHandlesTrailingQuerySeparators(): void
    {
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $blocks = new BlockRegistry(new ServiceLocator([]), []);
        $twig = new Environment(new ArrayLoader([]));
        $renderer = new PageRenderer($blocks, new DefaultTemplateResolver($twig), $twig);

        $resolver = new class implements \LiveUX\PageBuilderBundle\Contract\PreviewUrlResolverInterface {
            public ?string $url = ' /landing? ';

            public function resolvePageUrl(PageKey $pageKey): ?string
            {
                return $this->url;
            }
        };

        $editor = new \LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent(
            $manager,
            $blocks,
            $renderer,
            new \LiveUX\PageBuilderBundle\Auditor\PageAuditor([]),
            previewTokens: new \LiveUX\PageBuilderBundle\Service\PreviewTokenService('secret'),
            previewUrlResolver: $resolver,
        );

        self::assertTrue($editor->isPreviewAvailable());
        $editor->generatePreviewLink();
        self::assertMatchesRegularExpression('~^/landing\?pb_preview=[^&]+$~', (string) $editor->previewUrl);

        foreach (['', '   ', '#promo', 'mailto:a@b.com', 'tel:+1234', 'javascript:alert(1)'] as $bad) {
            $resolver->url = $bad;
            self::assertFalse($editor->isPreviewAvailable(), sprintf('Expected "%s" to be rejected', $bad));
            $editor->generatePreviewLink();
            self::assertNull($editor->previewUrl, sprintf('Expected previewUrl cleared for "%s"', $bad));
        }
    }
}
