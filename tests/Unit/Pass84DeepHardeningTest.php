<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Block\Core\ImageBannerBlock;
use LiveUX\PageBuilderBundle\Block\Core\RawHtmlBlock;
use LiveUX\PageBuilderBundle\Block\Core\VideoBlock;
use LiveUX\PageBuilderBundle\Bridge\FileManager\PageBuilderAssetUsageChecker;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBlock;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MissingMenuAuditRule;
use LiveUX\PageBuilderBundle\Command\DoctorCommand;
use LiveUX\PageBuilderBundle\Command\ImportPageCommand;
use LiveUX\PageBuilderBundle\Contract\BulkHierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\DataCollector\LiveUXHubDataCollector;
use LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\HierarchyNode;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageMeta;
use LiveUX\PageBuilderBundle\PageBuilderBundle;
use LiveUX\PageBuilderBundle\Preview\PatternPreviewUrlResolver;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\ReferenceExtractor;
use LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class Pass84DeepHardeningTest extends TestCase
{
    public function testContentSanitizerPreservesRelativeLinksLargeHtmlAndCapsDomNodeFloods(): void
    {
        $sanitizer = new ContentSanitizer();

        $rel = $sanitizer->sanitizeRichHtml('<body onload="alert(1)"><p><a href="/hakkimizda" title="About">About Us</a> <a href="#faq">FAQ</a></p><xmp><img src=x onerror=alert(1)></xmp></body>');
        self::assertStringContainsString('href="/hakkimizda"', $rel);
        self::assertStringContainsString('href="#faq"', $rel);
        self::assertStringNotContainsString('onload', $rel);
        self::assertStringNotContainsString('onerror', $rel);

        $unsafe = $sanitizer->sanitizeRichHtml('<p><a href="//evil.com">x</a> <a href="javascript:alert(1)">y</a></p>');
        self::assertStringNotContainsString('href=', $unsafe);

        $largeBody = '<p>' . str_repeat('a', 30000) . '</p>';
        $sanitizedLarge = $sanitizer->sanitizeRichHtml($largeBody);
        self::assertGreaterThan(29000, strlen($sanitizedLarge));

        $flood = str_repeat('<div>', 31) . str_repeat('<br>', 20000) . str_repeat('</div>', 31);
        $t0 = hrtime(true);
        $floodResult = $sanitizer->sanitizeRichHtml($flood);
        $elapsedMs = (hrtime(true) - $t0) / 1_000_000;
        self::assertLessThan(1500.0, $elapsedMs);
        self::assertLessThanOrEqual(5000, substr_count($floodResult, '<br'));

        self::assertSame('Hello', $sanitizer->sanitizePlainText("<b>Hel\0lo</b>"));
    }

    public function testUrlAndHostValidatorsRejectWhitespaceUserinfoMetacharactersAndInvalidIpv6(): void
    {
        $validator = new LinkValidator();
        $imgResolver = new PassThroughImageResolver();

        $badUrls = [
            'https://evil.com foo" onclick="alert(1)',
            'https://ex<script>.com/foo',
            'https://ex"ample.com/a.jpg',
            'https://user@evil.com:80@good.com/',
            'http://@evil.com/',
            'http://:80@evil.com/',
            'https://[::gggg]/foo',
        ];
        foreach ($badUrls as $bad) {
            self::assertFalse($validator->isSafe($bad), sprintf('Expected LinkValidator to reject %s', $bad));
            self::assertNull($imgResolver->resolve($bad), sprintf('Expected PassThroughImageResolver to reject %s', $bad));
        }

        self::assertTrue($validator->isSafe('https://[2001:db8::1]:8443/path?x=1'));
        self::assertSame('https://[2001:db8::1]:8443/path?x=1', $imgResolver->resolve('https://[2001:db8::1]:8443/path?x=1'));

        $savedCover = 'unset';
        $provider = new class($savedCover) implements HierarchyProviderInterface {
            public function __construct(public ?string &$savedCover)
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
                $this->savedCover = $imagePath;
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
        $sorter = new HierarchySorterComponent($registry, new EventDispatcher());
        $sorter->provider = 'cats';
        $sorter->updateCoverImage('1', 'https://user@evil.com/a.jpg');
        self::assertNull($savedCover);

        $previewResolver = new PatternPreviewUrlResolver(['*' => '/page/{code}']);
        self::assertNull($previewResolver->resolvePageUrl(PageKey::sections()));
        self::assertSame('/page/about', $previewResolver->resolvePageUrl(new PageKey('about')));
    }

    public function testSubmitFormEnforcesSchemaParityOptionlessSelectRejectionAndTextareaControlStrip(): void
    {
        $storage = new InMemoryStorage();
        $key = new PageKey('p84_form');
        $storage->saveDraft($key, [
            new BlockInstance(id: 'f1', type: 'core.form', data: [
                'fields' => [
                    ['label' => 'Your Message', 'type' => 'textarea', 'required' => true],
                    ['name' => 'topic', 'label' => 'Topic', 'type' => 'select', 'options' => '', 'required' => false],
                ],
            ]),
        ]);
        $storage->publish($key);

        $capturedValues = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(PageFormSubmittedEvent::class, static function (PageFormSubmittedEvent $e) use (&$capturedValues): void {
            $capturedValues = $e->data;
            $e->handled = true;
        });

        $controller = new PublicInteractionController(new PageManager($storage, $dispatcher), $dispatcher);

        // Optionless select rejects arbitrary non-empty values
        $badSelectReq = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p84_form',
            '_pb_block' => 'f1',
            'message' => 'Hello',
            'topic' => 'injected_option',
        ], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(422, $controller->submitForm($badSelectReq)->getStatusCode());

        // Omitted repeater name defaults to 'message', ANSI escape \x1B stripped while \n preserved
        $goodReq = Request::create('/pb/form', 'POST', [
            '_pb_page' => 'p84_form',
            '_pb_block' => 'f1',
            'message' => "Line 1\r\n\x1B[31mLine 2\x07",
            'topic' => '',
        ], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertSame(200, $controller->submitForm($goodReq)->getStatusCode());
        self::assertSame(['message' => "Line 1\n[31mLine 2", 'topic' => ''], $capturedValues);
    }

    public function testFileManagerAssetUsageCheckerFindsPercentEncodedSpaceAndUtf8MediaPaths(): void
    {
        if (!class_exists(VolumeConfig::class) || !class_exists(ProfileConfig::class)) {
            self::markTestSkipped('liveux/file-manager-bundle is not installed.');
        }

        $bannerBlock = new ImageBannerBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.image_banner' => static fn (): object => $bannerBlock]),
            ['core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Media']],
        );
        $extractor = new ReferenceExtractor($registry);
        $conn = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalStorage($conn, 'pb_p84_', true, $extractor);
        $manager = new PageManager($storage, new EventDispatcher());

        $key = new PageKey('p84_media');
        $manager->saveDraft($key, [
            new BlockInstance(id: 'img1', type: 'core.image_banner', data: [
                'desktopImage' => '/uploads/media/kampanya%202026/yaz%20g%C3%B6rseli.jpg',
            ]),
        ]);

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
        $fileRefs = $checker->findUsages($profile, $volume, 'kampanya 2026/yaz görseli.jpg', false);
        self::assertCount(1, $fileRefs);

        $folderRefs = $checker->findUsages($profile, $volume, 'kampanya 2026', true);
        self::assertCount(1, $folderRefs);
    }

    public function testMenuBlockPreservesUnseededMenuCodeAndBlocksPublishViaAuditRule(): void
    {
        if (!interface_exists(MenuSourceInterface::class)) {
            self::markTestSkipped('liveux/menu-builder-bundle is not installed.');
        }

        $menuStorage = new InMemoryMenuStorage();
        $menuManager = new MenuManager(
            $menuStorage,
            new TreeValidator(),
            new TreeSerializer(),
            new ChainUrlResolver([]),
            new MenuSecurityChecker(),
            new EventDispatcher(),
        );
        $menuBlock = new MenuBlock($menuManager, $menuStorage);
        $sanitized = $menuBlock->getSchema()->sanitizeData(['menuCode' => 'ghost_header_menu']);
        self::assertSame('ghost_header_menu', $sanitized['menuCode']);

        $registry = new BlockRegistry(
            new ServiceLocator([MenuBlock::BLOCK_TYPE => static fn (): object => $menuBlock]),
            [MenuBlock::BLOCK_TYPE => ['type' => MenuBlock::BLOCK_TYPE, 'label' => 'Menu', 'group' => 'Layout']],
        );
        $auditor = new PageAuditor([new MissingMenuAuditRule($menuStorage, [], null, $registry)]);
        $pageManager = new PageManager(new InMemoryStorage(), new EventDispatcher());

        $tmp = sys_get_temp_dir() . '/pb_p84_menu_' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($tmp, json_encode([
            'key' => 'p84_menu',
            'draftBlocks' => [
                ['id' => 'nav1', 'type' => MenuBlock::BLOCK_TYPE, 'active' => true, 'data' => ['menuCode' => 'ghost_header_menu']],
            ],
        ], JSON_THROW_ON_ERROR));

        try {
            $cmd = new ImportPageCommand($pageManager, $auditor, $registry);
            $tester = new CommandTester($cmd);
            $code = $tester->execute(['file' => $tmp, '--publish' => true]);
            self::assertSame(Command::FAILURE, $code);
            self::assertStringContainsString('Import publish blocked', $tester->getDisplay());
            self::assertNull($pageManager->load(new PageKey('p84_menu')));

            // Draft-only import preserves the unseeded menuCode without wiping to ''
            self::assertSame(Command::SUCCESS, $tester->execute(['file' => $tmp]));
            $savedDoc = $pageManager->load(new PageKey('p84_menu'));
            self::assertNotNull($savedDoc);
            self::assertSame('ghost_header_menu', $savedDoc->draftBlocks[0]->data['menuCode'] ?? null);
        } finally {
            @unlink($tmp);
        }
    }

    public function testBundleRespectsNullCachePoolAndDoctorCatchesStorageFailure(): void
    {
        $schema = BlockSchema::create()->addField('dyn', FieldType::SELECT, 'Dyn', '', false, 'content', '', [
            'choices' => ['None' => ''],
            'allowUnlisted' => true,
        ]);
        self::assertSame('custom_code_1', $schema->sanitizeData(['dyn' => 'custom_code_1'])['dyn']);
        self::assertSame('', $schema->sanitizeData(['dyn' => 'bad space!'])['dyn']);

        $bundle = new PageBuilderBundle();
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', true);
        $container->setParameter('kernel.secret', 'test_secret');
        $container->setParameter('kernel.bundles_metadata', []);
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([['storage' => ['driver' => 'memory'], 'cache_pool' => null]], $container);

        $rendererDef = $container->getDefinition(PageRenderer::class);
        self::assertNull($rendererDef->getArgument('$cache'));

        $failingStorage = $this->createStub(PageStorageInterface::class);
        $failingStorage->method('listPages')->willThrowException(new \RuntimeException('DB table missing'));
        $twig = new Environment(new ArrayLoader([]));
        $doctor = new DoctorCommand(
            $failingStorage,
            new BlockRegistry(new ServiceLocator([]), []),
            new HierarchyProviderRegistry(new ServiceLocator([]), []),
            new DefaultTemplateResolver($twig),
            new PassThroughImageResolver(),
            null,
        );
        $tester = new CommandTester($doctor);
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Storage health check failed: DB table missing', $tester->getDisplay());
    }

    public function testLiveUxHubDataCollectorSurvivesUnserializeResetAndNormalizesMetricStatuses(): void
    {
        $panels = [['id' => 'pb', 'label' => 'PageBuilder', 'template' => '@LiveUXPageBuilder/profiler/pb.html.twig', 'priority' => 10]];
        $collector = new LiveUXHubDataCollector($panels);
        $collector->collect(new Request(), new Response());

        /** @var LiveUXHubDataCollector $restored */
        $restored = unserialize(serialize($collector));
        self::assertSame($panels, $restored->getPanels());
        $restored->reset();
        self::assertSame($panels, $restored->getPanels());
        $restored->collect(new Request(), new Response());

        $fakeCollector = new class {
            /**
             * @return array<string, mixed>
             */
            public function getLiveuxProfilerSummary(): array
            {
                return [
                    'label' => 'Test',
                    'status' => 'warning',
                    'metrics' => [
                        ['label' => 'Errors', 'value' => 1, 'status' => 'error'],
                        ['label' => 'Warns', 'value' => 2, 'status' => 'warning'],
                        ['label' => 'Ok', 'value' => 3, 'status' => 'success'],
                        ['label' => 'Bad', 'value' => 4, 'status' => 'evil"><script>'],
                    ],
                ];
            }
        };

        $summary = $restored->summarize($fakeCollector, 'Fallback');
        self::assertSame('red', $summary['metrics'][0]['status'] ?? null);
        self::assertSame('yellow', $summary['metrics'][1]['status'] ?? null);
        self::assertSame('green', $summary['metrics'][2]['status'] ?? null);
        self::assertArrayNotHasKey('status', $summary['metrics'][3]);
    }

    public function testPageEditorRepeaterHandlesSchemaDefaultsNonSequentialKeysAndStateRevisionBumps(): void
    {
        $formBlock = new FormBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.form' => static fn (): object => $formBlock]),
            ['core.form' => ['type' => 'core.form', 'label' => 'Form', 'group' => 'Core']],
        );
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $twig = new Environment(new ArrayLoader([]));
        $editor = new PageEditorComponent(
            $manager,
            $registry,
            new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig),
            new PageAuditor([]),
        );

        // Block omitting 'fields' relies on FormBlock::DEFAULT_FIELDS (3 items: name, email, message)
        $editor->blocksJson = json_encode([
            ['id' => 'f_def', 'type' => 'core.form', 'v' => 1, 'active' => true, 'data' => ['title' => 'Contact']],
        ], JSON_THROW_ON_ERROR);

        $editor->addRepeaterItem('f_def', 'fields');
        $afterAdd = $editor->getBlockInstances()[0]->data['fields'];
        self::assertCount(4, $afterAdd);
        self::assertSame('name', $afterAdd[0]['name']);

        // Non-sequential JSON keys [1 => A, 2 => B]
        $editor->blocksJson = json_encode([
            [
                'id' => 'f_nonseq',
                'type' => 'core.form',
                'v' => 1,
                'active' => true,
                'data' => [
                    'fields' => [
                        1 => ['name' => 'first', 'label' => 'First', 'type' => 'text', 'required' => true],
                        2 => ['name' => 'second', 'label' => 'Second', 'type' => 'email', 'required' => false],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $revBefore = $editor->stateRevision;
        $editor->moveRepeaterItem('f_nonseq', 'fields', 0, 1);
        self::assertGreaterThan($revBefore, $editor->stateRevision);
        $reordered = $editor->getBlockInstances()[0]->data['fields'];
        self::assertSame('second', $reordered[0]['name']);
        self::assertSame('first', $reordered[1]['name']);

        $revBeforeRemove = $editor->stateRevision;
        $editor->removeRepeaterItem('f_nonseq', 'fields', 0);
        self::assertGreaterThan($revBeforeRemove, $editor->stateRevision);
        $afterRemove = $editor->getBlockInstances()[0]->data['fields'];
        self::assertCount(1, $afterRemove);
        self::assertSame('first', $afterRemove[0]['name']);
    }

    public function testContentSanitizerDiWiringExplicitlyNullsHtmlSanitizerAndPageMetaHardensOgImage(): void
    {
        $bundle = new PageBuilderBundle();
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);

        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', true);
        $extension->load([['storage' => ['driver' => 'memory']]], $container);

        $sanitizerDef = $container->getDefinition(ContentSanitizer::class);
        self::assertNull($sanitizerDef->getArgument('$htmlSanitizer'));

        self::assertSame([], PageMeta::normalize(['ogImage' => 'https://user@evil.com:80@good.com/og.jpg']));
        self::assertSame([], PageMeta::normalize(['ogImage' => 'https://ex"ample.com/og.jpg']));
        self::assertSame([], PageMeta::normalize(['ogImage' => 'https://[::gggg]/og.jpg']));
        self::assertSame([], PageMeta::normalize(['ogImage' => "https://example.com/\nog.jpg"]));
        self::assertSame([], PageMeta::normalize(['ogImage' => '/uploads/bad"quote.jpg']));
        self::assertSame([], PageMeta::normalize(['ogImage' => 'javascript:alert(1)']));

        self::assertSame(
            ['ogImage' => '/uploads/media/kampanya%202026/yaz.jpg'],
            PageMeta::normalize(['ogImage' => '/uploads/media/kampanya%202026/yaz.jpg']),
        );
        self::assertSame(
            ['ogImage' => 'uploads/media/kampanya 2026/yaz görseli.jpg'],
            PageMeta::normalize(['ogImage' => 'uploads/media/kampanya 2026/yaz görseli.jpg']),
        );
    }

    public function testReferenceExtractorCanonicalizesEncodedMediaOgImageAndSelfHostedVideoLinks(): void
    {
        if (!class_exists(ProfileConfig::class) || !class_exists(VolumeConfig::class)) {
            self::markTestSkipped('liveux/file-manager-bundle is not installed.');
        }

        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.image_banner' => static fn (): object => new ImageBannerBlock(),
                'core.video' => static fn (): object => new VideoBlock(),
            ]),
            [
                'core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Media'],
                'core.video' => ['type' => 'core.video', 'label' => 'Video', 'group' => 'Content'],
            ],
        );
        $extractor = new ReferenceExtractor($registry);
        $conn = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalStorage($conn, 'pb_p85_', true, $extractor);
        $manager = new PageManager($storage, new EventDispatcher());
        $key = new PageKey('cms.page', '85', 'tr');

        $manager->saveDraft(
            key: $key,
            draftBlocks: [
                new BlockInstance('b_img', 'core.image_banner', 1, true, [
                    'desktopImage' => '/uploads/media/kampanya%202026/yaz%20%c3%b6zel.jpg?v=2#hero',
                ]),
                new BlockInstance('b_vid', 'core.video', 1, true, [
                    'url' => '/uploads/media/tan%C4%B1t%C4%B1m%20videosu/reklam,2026.mp4?autoplay=0',
                ]),
            ],
            draftMeta: ['ogImage' => '/uploads/media/og%20g%C3%B6rsel/kapak.webp?cb=9'],
        );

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

        self::assertCount(1, $checker->findUsages($profile, $volume, 'kampanya 2026/yaz özel.jpg', false));
        self::assertCount(1, $checker->findUsages($profile, $volume, 'tanıtım videosu/reklam,2026.mp4', false));
        self::assertCount(1, $checker->findUsages($profile, $volume, 'og görsel/kapak.webp', false));
    }

    public function testPageEditorPerControlRevisionIsolatesClampedInputsAndPreservesUnlistedMenuSelect(): void
    {
        $sliderBlock = new class extends AbstractPageBlock {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()
                    ->addText('title', 'Title', 'Featured')
                    ->addNumber('delay', 'Delay', 5000, 500, 15000)
                    ->addField('menuCode', FieldType::SELECT, 'Menu', 'main_nav', false, 'content', '', [
                        'choices' => ['Main Nav' => 'main_nav'],
                        'allowUnlisted' => true,
                    ]);
            }
        };
        $rawBlock = new RawHtmlBlock(new ContentSanitizer(), false);

        $registry = new BlockRegistry(
            new ServiceLocator([
                'test.slider' => static fn (): object => $sliderBlock,
                'core.raw_html' => static fn (): object => $rawBlock,
            ]),
            [
                'test.slider' => ['type' => 'test.slider', 'label' => 'Slider', 'group' => 'Content'],
                'core.raw_html' => ['type' => 'core.raw_html', 'label' => 'Raw HTML', 'group' => 'Content'],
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

        $editor->blocksJson = json_encode([
            ['id' => 's1', 'type' => 'test.slider', 'v' => 1, 'active' => true, 'data' => ['title' => 'Hero', 'delay' => 5000, 'menuCode' => 'ghost_header_menu']],
            ['id' => 'r1', 'type' => 'core.raw_html', 'v' => 1, 'active' => true, 'data' => ['mode' => 'sanitized', 'code' => '<p>Hi</p>']],
        ], JSON_THROW_ON_ERROR);

        $stateRevBefore = $editor->stateRevision;
        $titleIdBefore = $editor->controlId('pb-field', 'field:s1:title');
        $delayIdBefore = $editor->controlId('pb-field', 'field:s1:delay');

        $editor->updateField('s1', 'delay', '99999');
        self::assertSame(15000, $editor->getBlockInstances()[0]->data['delay']);
        self::assertSame($stateRevBefore, $editor->stateRevision);
        self::assertSame($titleIdBefore, $editor->controlId('pb-field', 'field:s1:title'));
        self::assertNotSame($delayIdBefore, $editor->controlId('pb-field', 'field:s1:delay'));

        $modeIdBefore = $editor->controlId('pb-field', 'field:r1:mode');
        $editor->updateField('r1', 'mode', 'raw');
        self::assertSame('sanitized', $editor->getBlockInstances()[1]->data['mode']);
        self::assertNotSame($modeIdBefore, $editor->controlId('pb-field', 'field:r1:mode'));

        // Unlisted custom menuCode must remain selectable via allowUnlisted (no optional bridge dependency required)
        $editor->updateField('s1', 'menuCode', 'custom_footer_2026');
        self::assertSame('custom_footer_2026', $editor->getBlockInstances()[0]->data['menuCode']);

        // SEO ogImage rejection bumps only seo:ogImage control ID
        $seoTitleBefore = $editor->controlId('pb-seo-title', 'seo:title');
        $seoOgBefore = $editor->controlId('pb-seo-og', 'seo:ogImage');
        $editor->updatePageMeta('ogImage', 'javascript:alert(1)');
        self::assertSame('', $editor->getPageMeta()['ogImage']);
        self::assertSame($seoTitleBefore, $editor->controlId('pb-seo-title', 'seo:title'));
        self::assertNotSame($seoOgBefore, $editor->controlId('pb-seo-og', 'seo:ogImage'));

        // cancelSchedule bumps schedule control ID
        $schedIdBefore = $editor->controlId('pb-schedule-input', 'schedule');
        $editor->cancelSchedule();
        self::assertNotSame($schedIdBefore, $editor->controlId('pb-schedule-input', 'schedule'));
    }

    public function testHierarchySorterIncrementsStateRevisionOnSingleAndBulkVisibilityToggles(): void
    {
        $provider = new class implements BulkHierarchyProviderInterface {
            public function getNodes(?string $parentId): array
            {
                return [
                    new HierarchyNode('10', 'Mugs', 0, true),
                    new HierarchyNode('20', 'Pens', 1, false),
                ];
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
            }

            public function moveNode(string $nodeId, ?string $newParentId, int $position): void
            {
            }

            public function getCardTemplate(): ?string
            {
                return null;
            }

            public function bulkToggleVisibility(array $nodeIds, bool $visible): void
            {
            }
        };

        $registry = new HierarchyProviderRegistry(
            new ServiceLocator(['catalog' => static fn (): object => $provider]),
            ['catalog' => ['name' => 'catalog', 'label' => 'Catalog']],
        );
        $sorter = new HierarchySorterComponent($registry, new EventDispatcher());
        $sorter->provider = 'catalog';

        self::assertSame(0, $sorter->stateRevision);
        $sorter->toggleVisibility('10', false);
        self::assertSame(1, $sorter->stateRevision);
        $sorter->bulkToggleVisibility(['10', '20'], true);
        self::assertSame(2, $sorter->stateRevision);
    }
}
