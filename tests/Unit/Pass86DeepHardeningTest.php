<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Block\Core\ImageBannerBlock;
use LiveUX\PageBuilderBundle\Block\Core\RichTextBlock;
use LiveUX\PageBuilderBundle\Bridge\FileManager\PageBuilderAssetUsageChecker;
use LiveUX\PageBuilderBundle\Command\ImportPageCommand;
use LiveUX\PageBuilderBundle\Contract\BatchableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\DataCollector\LiveUXHubDataCollector;
use LiveUX\PageBuilderBundle\Diff\BlockTreeDiffer;
use LiveUX\PageBuilderBundle\Event\BlockInteractionEvent;
use LiveUX\PageBuilderBundle\Event\PageDraftSavedEvent;
use LiveUX\PageBuilderBundle\Experiment\AbCookieResponseListener;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\HierarchyNode;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageMeta;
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
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\ReferenceExtractor;
use LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class Pass86DeepHardeningTest extends TestCase
{
    public function testNestedSlotBombIsCappedBeforeHydrationInEditorAndCliImport(): void
    {
        $columns = new ColumnsBlock();
        $rich = new RichTextBlock(new ContentSanitizer());
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.columns' => static fn (): object => $columns,
                'core.rich_text' => static fn (): object => $rich,
            ]),
            [
                'core.columns' => ['type' => 'core.columns', 'label' => 'Columns', 'group' => 'Layout'],
                'core.rich_text' => ['type' => 'core.rich_text', 'label' => 'Rich Text', 'group' => 'Content', 'allowInSlots' => true],
            ],
        );

        $childrenBomb = array_fill(0, 5000, ['type' => 'core.rich_text', 'data' => ['html' => '<p>x</p>']]);
        $json = json_encode([
            ['type' => 'core.columns', 'slots' => ['left' => $childrenBomb]],
        ], JSON_THROW_ON_ERROR);

        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $twig = new Environment(new ArrayLoader([]));
        $editor = new PageEditorComponent(
            $manager,
            $registry,
            new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig),
            new PageAuditor([]),
        );

        $t0 = hrtime(true);
        $editor->importJson($json);
        $elapsedEditorMs = (hrtime(true) - $t0) / 1_000_000;
        self::assertLessThan(500.0, $elapsedEditorMs);
        $imported = $editor->getBlockInstances();
        self::assertCount(1, $imported);
        self::assertCount(20, $imported[0]->slots['left'] ?? []);

        $tmp = sys_get_temp_dir() . '/pb_p86_slot_bomb_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($tmp, json_encode(['key' => 'p86_bomb', 'blocks' => json_decode($json, true)], JSON_THROW_ON_ERROR));
        try {
            $cmd = new ImportPageCommand($manager, new PageAuditor([]), $registry);
            $tester = new CommandTester($cmd);
            $t1 = hrtime(true);
            self::assertSame(Command::SUCCESS, $tester->execute(['file' => $tmp]));
            $elapsedCliMs = (hrtime(true) - $t1) / 1_000_000;
            self::assertLessThan(500.0, $elapsedCliMs);
            $saved = $manager->load(new PageKey('p86_bomb'));
            self::assertNotNull($saved);
            self::assertCount(20, $saved->draftBlocks[0]->slots['left'] ?? []);
        } finally {
            @unlink($tmp);
        }
    }

    public function testAllUrlAndImageValidatorsRejectHtmlMetacharactersEverywhere(): void
    {
        $validator = new LinkValidator();
        self::assertFalse($validator->isSafe('/promo" onclick="alert(1)'));
        self::assertFalse($validator->isSafe('/<script>alert(1)</script>'));
        self::assertFalse($validator->isSafe('mailto:<svg/onload=alert(1)>'));
        self::assertFalse($validator->isSafe('mailto:a/b@example.com'));
        self::assertFalse($validator->isSafe('https://example.com/x"onmouseover="alert(1)'));
        self::assertFalse($validator->isSafe("https://example.com/x'y"));
        self::assertFalse($validator->isSafe('https://example.com/x`y'));
        self::assertTrue($validator->isSafe('mailto:hello@example.com?subject=Hi%20There'));

        self::assertSame([], PageMeta::normalize(['ogImage' => 'https://example.com/og.jpg"><script>alert(1)</script>']));
        self::assertSame([], PageMeta::normalize(['ogImage' => "https://example.com/og.jpg'onload='1"]));
        self::assertSame(
            ['ogImage' => 'uploads/media/kampanya 2026/yaz görseli.jpg'],
            PageMeta::normalize(['ogImage' => 'uploads/media/kampanya 2026/yaz görseli.jpg']),
        );

        $resolver = new PassThroughImageResolver();
        self::assertNull($resolver->resolve('/uploads/a"onload="alert(1).jpg'));
        self::assertNull($resolver->resolve('https://example.com/a"onload="alert(1).jpg'));
        self::assertSame('/uploads/yaz%20gorseli.jpg', $resolver->resolve('/uploads/yaz gorseli.jpg'));

        $capturedCover = 'untouched';
        $provider = new class($capturedCover) implements HierarchyProviderInterface {
            public function __construct(private string &$captured)
            {
            }

            public function getNodes(?string $parentId): array
            {
                return [new HierarchyNode('1', 'Node', 0, true)];
            }

            public function getBreadcrumbs(?string $nodeId): array
            {
                return [];
            }

            public function reorder(?string $parentId, array $orderedIds): void
            {
            }

            public function toggleVisibility(string $nodeId, bool $visible): void
            {
            }

            public function updateCoverImage(string $nodeId, ?string $imagePath): void
            {
                $this->captured = (string) ($imagePath ?? 'NULL');
            }

            public function moveNode(string $nodeId, ?string $newParentId, int $position): void
            {
            }

            public function getCardTemplate(): ?string
            {
                return null;
            }
        };
        $sorter = new HierarchySorterComponent(
            new HierarchyProviderRegistry(
                new ServiceLocator(['cat' => static fn (): object => $provider]),
                ['cat' => ['name' => 'cat', 'label' => 'Cat', 'supportsCoverEdit' => true]],
            ),
            new EventDispatcher(),
        );
        $sorter->provider = 'cat';
        $sorter->updateCoverImage('1', 'https://example.com/bad"quote.jpg');
        self::assertSame('NULL', $capturedCover);
    }

    public function testPublicInteractionControllerEnforcesSameOriginAndValidatesTelFields(): void
    {
        $storage = new InMemoryStorage();
        $dispatcher = new EventDispatcher();
        $manager = new PageManager($storage, $dispatcher);
        $key = new PageKey('contact_p86');
        $manager->publish($key, 'tester', '', [
            new BlockInstance('f1', 'core.form', 1, true, [
                'formName' => 'lead',
                'fields' => [
                    ['name' => 'phone', 'label' => 'Phone', 'type' => 'tel', 'required' => true],
                ],
            ]),
        ]);

        $tracked = 0;
        $dispatcher->addListener(BlockInteractionEvent::class, static function () use (&$tracked): void {
            ++$tracked;
        });

        $controller = new PublicInteractionController($manager, $dispatcher, null, null, true);

        // Cross-site beacon is dropped
        $crossTrack = Request::create(
            'https://shop.example.com/_liveux/page-builder/track',
            'POST',
            [],
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://evil.example'],
            json_encode(['pageKey' => 'contact_p86', 'blockId' => 'b1', 'blockType' => 'core.cta'], JSON_THROW_ON_ERROR),
        );
        $controller->trackInteraction($crossTrack);
        self::assertSame(0, $tracked);

        // Same-origin beacon succeeds
        $sameTrack = Request::create(
            'https://shop.example.com/_liveux/page-builder/track',
            'POST',
            [],
            [],
            [],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'https://shop.example.com'],
            json_encode(['pageKey' => 'contact_p86', 'blockId' => 'b1', 'blockType' => 'core.cta'], JSON_THROW_ON_ERROR),
        );
        $controller->trackInteraction($sameTrack);
        self::assertSame(1, $tracked);

        // Cross-origin form POST returns 403 even when csrfTokenManager is null
        $crossForm = Request::create(
            'https://shop.example.com/_liveux/page-builder/form',
            'POST',
            ['_pb_page' => $key->toString(), '_pb_block' => 'f1', 'phone' => '+90 532 000 0000'],
            [],
            [],
            ['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_ACCEPT' => 'application/json'],
        );
        self::assertSame(403, $controller->submitForm($crossForm)->getStatusCode());

        // Invalid tel rejected with 422; valid tel accepted with 200
        $badTel = Request::create(
            'https://shop.example.com/_liveux/page-builder/form',
            'POST',
            ['_pb_page' => $key->toString(), '_pb_block' => 'f1', 'phone' => 'not-a-phone-number'],
            [],
            [],
            ['HTTP_ORIGIN' => 'https://shop.example.com', 'HTTP_ACCEPT' => 'application/json'],
        );
        self::assertSame(422, $controller->submitForm($badTel)->getStatusCode());

        $goodTel = Request::create(
            'https://shop.example.com/_liveux/page-builder/form',
            'POST',
            ['_pb_page' => $key->toString(), '_pb_block' => 'f1', 'phone' => '+90 (532) 123-4567'],
            [],
            [],
            ['HTTP_ORIGIN' => 'https://shop.example.com', 'HTTP_ACCEPT' => 'application/json'],
        );
        self::assertSame(200, $controller->submitForm($goodTel)->getStatusCode());
    }

    public function testJsonExportEnforcesImportExportPermission(): void
    {
        $auth = $this->createStub(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => $attribute === PageBuilderPermissions::VIEW,
        );
        $registry = new BlockRegistry(new ServiceLocator([]), []);
        $twig = new Environment(new ArrayLoader([]));
        $editor = new PageEditorComponent(
            new PageManager(new InMemoryStorage(), new EventDispatcher()),
            $registry,
            new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig),
            new PageAuditor([]),
            $auth,
        );

        self::assertFalse($editor->canImportExport());
        $editor->showJson = true;
        $editor->guardReRender();
        self::assertFalse($editor->showJson);

        try {
            $editor->toggleJson();
            self::fail('Expected AccessDeniedException on toggleJson() without IMPORT_EXPORT.');
        } catch (AccessDeniedException) {
            self::assertFalse($editor->showJson);
        }

        $this->expectException(AccessDeniedException::class);
        $editor->getExportJson();
    }

    public function testHttpCacheSafetyPreviewIsolationAndProfilerCollectAfterUnserialize(): void
    {
        // 1. FormBlock marks request private when generating a session CSRF token
        $stack = new RequestStack();
        $req = new Request();
        $stack->push($req);

        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('getToken')->willReturn(new CsrfToken('id', 'tok_123'));

        $formBlock = new FormBlock(null, $csrf, $stack);
        $ctx = new BlockContext(
            block: new BlockInstance('f1', 'core.form'),
            pageKey: new PageKey('home'),
            isEditor: false,
        );
        $resolved = $formBlock->resolve($ctx);
        self::assertSame('tok_123', $resolved['csrfToken']);
        self::assertTrue($req->attributes->get(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR));

        // 2. AbCookieResponseListener marks response private but suppresses 30-day cookies during draft preview
        $previewReq = Request::create('https://shop.example.com/?pb_preview=tok');
        $previewReq->attributes->set(PreviewContext::REQUEST_ATTRIBUTE, true);
        $previewStack = new RequestStack();
        $previewStack->push($previewReq);

        $assigner = new VariantAssigner($previewStack);
        $assigner->assign('hero_exp', 100);

        $listener = new AbCookieResponseListener($assigner);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $resp = new Response('ok');
        $resp->setPublic();
        $resp->setSharedMaxAge(600);
        $listener(new ResponseEvent($kernel, $previewReq, HttpKernelInterface::MAIN_REQUEST, $resp));

        self::assertTrue($resp->headers->hasCacheControlDirective('private'));
        self::assertCount(0, $resp->headers->getCookies());

        // 3. PreviewTokenService rejects internal keys
        $tokens = new PreviewTokenService('super-secret-key-for-p86');
        self::assertFalse($tokens->isValid('anything.0000000000000000000000000000000000000000000000000000000000000000', PageKey::sections()));
        try {
            $tokens->generateToken(PageKey::sections());
            self::fail('Expected InvalidArgumentException for internal PageKey.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        // 4. LiveUXHubDataCollector preserves panels across unserialize() -> collect()
        $panels = [['id' => 'pb', 'label' => 'PageBuilder', 'template' => '@LiveUXPageBuilder/profiler/pb.html.twig', 'priority' => 10]];
        $collector = new LiveUXHubDataCollector($panels);
        /** @var LiveUXHubDataCollector $restored */
        $restored = unserialize(serialize($collector));
        $restored->collect(new Request(), new Response());
        self::assertSame($panels, $restored->getPanels());
    }

    public function testWarmFragmentCacheSkipsPreloadEvenWhenPrecedingUncachedBlockRendersEmpty(): void
    {
        $emptyFirstBlock = new class extends AbstractPageBlock {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function shouldRender(BlockContext $context, array $resolvedData): bool
            {
                return false;
            }
        };

        $preloadCalls = 0;
        $cachedGridBlock = new class($preloadCalls) extends AbstractPageBlock implements BatchableBlockInterface, CacheableBlockInterface {
            public function __construct(private int &$calls)
            {
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function preload(array $instances, PageKey $pageKey): array
            {
                ++$this->calls;

                return ['warm' => 'yes'];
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
                return ['grid_tag'];
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'grid.html.twig';
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator([
                'test.empty' => static fn (): object => $emptyFirstBlock,
                'test.grid' => static fn (): object => $cachedGridBlock,
            ]),
            [
                'test.empty' => ['type' => 'test.empty', 'label' => 'Empty', 'group' => 'Core'],
                'test.grid' => ['type' => 'test.grid', 'label' => 'Grid', 'group' => 'Core'],
            ],
        );
        $twig = new Environment(new ArrayLoader([
            'grid.html.twig' => '<div data-first="{{ is_first ? 1 : 0 }}">Grid</div>',
        ]));
        $cache = new ArrayAdapter();
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, $cache);

        $blocks = [
            new BlockInstance('b0', 'test.empty'),
            new BlockInstance('b1', 'test.grid'),
        ];
        $pageKey = new PageKey('home_p86');

        // Cold render: preloads once and caches b1 with is_first=true
        $html1 = $renderer->renderBlocks($pageKey, $blocks);
        self::assertSame('<div data-first="1">Grid</div>', $html1);
        self::assertSame(1, $preloadCalls);

        // Warm render: preloadForActiveBlocks hits warm is_first=true fragment and skips preload() completely!
        $html2 = $renderer->renderBlocks($pageKey, $blocks);
        self::assertSame('<div data-first="1">Grid</div>', $html2);
        self::assertSame(1, $preloadCalls);
    }

    public function testBatchAssetUsageChecksLinkedDocumentsSavedSectionsAndSuppressesInternalEvents(): void
    {
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.cta' => static fn (): object => new CtaBlock(),
                'core.image_banner' => static fn (): object => new ImageBannerBlock(),
            ]),
            [
                'core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Conversion'],
                'core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Media'],
            ],
        );
        $extractor = new ReferenceExtractor($registry);
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalStorage($conn, 'pb_p86_', true, $extractor);
        $dispatcher = new EventDispatcher();

        $draftEvents = [];
        $dispatcher->addListener(PageDraftSavedEvent::class, static function (PageDraftSavedEvent $e) use (&$draftEvents): void {
            $draftEvents[] = $e->document->key->toString();
        });

        $manager = new PageManager($storage, $dispatcher);
        $manager->saveSection(
            new BlockInstance('sec1', 'core.image_banner', 1, true, ['desktopImage' => '/uploads/media/reusable/banner.webp']),
            'Reusable Banner',
            'editor',
        );
        // Saving to internal __pb_sections must NOT fire public PageDraftSavedEvent
        self::assertSame([], $draftEvents);

        $pageKey = new PageKey('catalog_p86');
        $manager->saveDraft($pageKey, [
            new BlockInstance('cta1', 'core.cta', 1, true, [
                'buttonUrl' => '/uploads/media/brochures/katalog%202026.pdf?dl=1',
            ]),
        ]);
        self::assertSame([$pageKey->toString()], $draftEvents);

        if (class_exists(ProfileConfig::class) && class_exists(VolumeConfig::class)) {
            /** @var ProfileConfig $profile */
            $profile = (new \ReflectionClass(ProfileConfig::class))->newInstanceWithoutConstructor();
            $volume = new VolumeConfig(
                name: 'media',
                label: 'Media',
                group: 'local',
                driver: 'local',
                path: '/var/www/public/uploads/media',
                urlPrefix: '/uploads/media',
            );
            $checker = new PageBuilderAssetUsageChecker($manager);

            $pdfUsages = $checker->findUsages($profile, $volume, 'brochures/katalog 2026.pdf', false);
            self::assertCount(1, $pdfUsages);

            $sectionUsages = $checker->findUsages($profile, $volume, 'reusable/banner.webp', false);
            self::assertCount(1, $sectionUsages);
            self::assertSame('Saved Sections > core.image_banner', $sectionUsages[0]->label);
        }
    }

    public function testEditorRejectedWritesBumpControlRevMoveBlockPinsLockedCopyPageUsesLiveStateAndDifferIgnoresParentMove(): void
    {
        $cta = new CtaBlock();
        $form = new FormBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.cta' => static fn (): object => $cta,
                'core.form' => static fn (): object => $form,
            ]),
            [
                'core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Conversion'],
                'core.form' => ['type' => 'core.form', 'label' => 'Form', 'group' => 'Interactive'],
            ],
        );
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $twig = new Environment(new ArrayLoader([]));
        $editor = new PageEditorComponent(
            $manager,
            $registry,
            new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig),
            new PageAuditor([]),
        );
        $editor->mount('unsaved_src', 'tr', 'standart', 'b2c');

        $editor->blocksJson = json_encode([
            ['id' => 'locked_top', 'type' => 'core.cta', 'v' => 1, 'active' => true, 'locked' => true, 'data' => ['heading' => 'Pinned']],
            ['id' => 'movable_2', 'type' => 'core.form', 'v' => 1, 'active' => true, 'locked' => false, 'data' => ['title' => 'Lead']],
        ], JSON_THROW_ON_ERROR);
        $editor->updatePageMeta('title', 'Live SEO Title');

        // 1. Over-100KB rejected writes bump controlId so UnsyncedInputsTracker resets the DOM input
        $headingCtrlBefore = $editor->controlId('pb-field', 'field:movable_2:title');
        $editor->updateField('movable_2', 'title', str_repeat('A', 102405));
        self::assertNotNull($editor->errorMessage);
        self::assertNotSame($headingCtrlBefore, $editor->controlId('pb-field', 'field:movable_2:title'));

        $repCtrlBefore = $editor->controlId('pb-rep', 'rep:movable_2:fields:0:label');
        $editor->updateRepeaterItemField('movable_2', 'fields', 0, 'label', str_repeat('B', 102405));
        self::assertNotSame($repCtrlBefore, $editor->controlId('pb-rep', 'rep:movable_2:fields:0:label'));

        // 2. moveBlock cannot displace a locked sibling
        $editor->moveBlock('movable_2', -1);
        self::assertSame('locked_top', $editor->getBlockInstances()[0]->id);
        self::assertSame('movable_2', $editor->getBlockInstances()[1]->id);

        // 3. copyPage copies live unsaved canvas blocks + SEO meta to a distinct targetChannel with fresh block IDs
        $editor->copyPage('copied_landing', 'en', 'standart', 'b2b');
        self::assertNull($editor->errorMessage);
        $copiedDoc = $manager->load(new PageKey('copied_landing', 'en', 'standart', 'b2b'));
        self::assertNotNull($copiedDoc);
        self::assertCount(2, $copiedDoc->draftBlocks);
        self::assertSame('Live SEO Title', $copiedDoc->draftMeta['title'] ?? null);
        self::assertNotSame('locked_top', $copiedDoc->draftBlocks[0]->id);
        self::assertNotSame('movable_2', $copiedDoc->draftBlocks[1]->id);

        // 4. BlockTreeDiffer does not mark nested slot children as MOVED when only their parent container moved
        $child = new BlockInstance('child_1', 'core.cta', 1, true, ['heading' => 'Inside Slot']);
        $col = new BlockInstance('col_1', 'core.columns', 1, true, [], ['left' => [$child]]);
        $banner = new BlockInstance('ban_1', 'core.cta', 1, true, ['heading' => 'Top']);

        $differ = new BlockTreeDiffer();
        $diff = $differ->diff([$banner, $col], [$col, $banner]);
        $childChanges = array_values(array_filter(
            $diff,
            static fn (array $e): bool => $e['id'] === 'child_1',
        ));
        self::assertSame([], $childChanges);
    }
}
