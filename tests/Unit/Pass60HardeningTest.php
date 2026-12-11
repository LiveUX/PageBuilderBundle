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
}
