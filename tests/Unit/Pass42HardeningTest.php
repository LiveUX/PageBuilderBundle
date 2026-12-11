<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\AbTestBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Block\Core\ImageBannerBlock;
use LiveUX\PageBuilderBundle\Block\Core\RawHtmlBlock;
use LiveUX\PageBuilderBundle\Block\Core\VideoBlock;
use LiveUX\PageBuilderBundle\Command\ExportPageCommand;
use LiveUX\PageBuilderBundle\Contract\BatchableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\Diff\BlockTreeDiffer;
use LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\EntityPickerRegistry;
use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\JsonFileStorage;
use LiveUX\PageBuilderBundle\Twig\Components\EntityPickerComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

final class Pass42HardeningTest extends TestCase
{
    public function testPreviewContextWeakMapPreventsObjectIdReuseLeak(): void
    {
        $tokens = new PreviewTokenService('pass42-secret-key-at-least-32-bytes!!');
        $key = new PageKey('home');
        $validToken = $tokens->generateToken($key);
        $stack = new RequestStack();
        $ctx = new PreviewContext($stack, $tokens);

        // Push & release a preview sub-request so PHP can recycle its spl_object_id
        $main = Request::create('https://shop.example/');
        $stack->push($main);

        $sub1 = Request::create('https://shop.example/?pb_preview=' . rawurlencode($validToken));
        $stack->push($sub1);
        self::assertTrue($ctx->isPreview($key));
        $stack->pop();
        unset($sub1);

        // Allocate fresh sub-requests without token; none may inherit preview=true
        for ($i = 0; $i < 10; ++$i) {
            $sub2 = Request::create('https://shop.example/public-' . $i);
            $stack->push($sub2);
            self::assertFalse($ctx->isPreview($key));
            $stack->pop();
            unset($sub2);
        }
    }

    public function testPreviewTokenDomainSeparationLegacyFallbackAndTtlCap(): void
    {
        $secret = 'pass42-secret-key-at-least-32-bytes!!';
        $service = new PreviewTokenService($secret);
        $key = new PageKey('home', 'tr');

        // Extreme TTL must not overflow to float
        $token = $service->generateToken($key, PHP_INT_MAX);
        self::assertTrue($service->isValid($token, $key));

        // Legacy unprefixed HMAC signature still validates for in-flight links
        $payload = rtrim(strtr(base64_encode($key->toString() . '|' . (time() + 600)), '+/', '-_'), '=');
        $legacyToken = $payload . '.' . hash_hmac('sha256', $payload, $secret);
        self::assertTrue($service->isValid($legacyToken, $key));
        self::assertNotSame(explode('.', $legacyToken)[1], explode('.', $service->generateToken($key, 600))[1]);
    }

    public function testBlockInstanceStyleAllowsBurlywoodAndBlocksCssCommentInjection(): void
    {
        self::assertSame('burlywood', BlockInstance::sanitizeStyleValue('burlywood'));
        self::assertSame('#ff8800', BlockInstance::sanitizeStyleValue('#ff8800'));
        self::assertNull(BlockInstance::sanitizeStyleValue('red /*'));
        self::assertNull(BlockInstance::sanitizeStyleValue('*/ blue'));
        self::assertNull(BlockInstance::sanitizeStyleValue('url(https://evil.com/x)'));
        self::assertNull(BlockInstance::sanitizeStyleValue('expression(alert(1))'));
        self::assertNull(BlockInstance::sanitizeStyleValue('-moz-binding(x)'));
        self::assertNull(BlockInstance::sanitizeStyleValue('foo -moz-binding(x)'));
        self::assertNull(BlockInstance::sanitizeStyleValue('@import foo'));
    }

    public function testPageKeyNormalizesSegmentsAndRoundTripsAcrossStorages(): void
    {
        $key = new PageKey('home', 'zh_CN', 'Standart', 'Web');
        self::assertSame('home::zh_cn::standart::web', $key->toString());
        self::assertSame($key->toString(), PageKey::fromString($key->toString())->toString());

        $delimKey = new PageKey('a::b', 'tr');
        self::assertSame('a_b', $delimKey->code);
        self::assertSame('tr', $delimKey->locale);

        $tmpDir = sys_get_temp_dir() . '/pb_pass42_jfs_' . bin2hex(random_bytes(4));
        $jfs = new JsonFileStorage($tmpDir);
        try {
            $jfs->saveDraft(new PageKey('home', 'zh_CN'), [new BlockInstance('b1', 'core.cta')]);
            $listed = $jfs->listPages();
            self::assertCount(1, $listed);
            self::assertNotNull($jfs->load($listed[0]), 'JsonFileStorage::load(listPages()[0]) must find zh_CN page.');

            $pub = $jfs->publish(new PageKey('home', 'zh_CN'), 'admin', 'v1');
            $revs = $jfs->listRevisions(new PageKey('home', 'zh_CN'));
            self::assertCount(1, $revs);
            self::assertSame($pub->version, $jfs->findRevision(new PageKey('home', 'zh_CN'), $revs[0]->id)?->version);
        } finally {
            $this->removeDirectory($tmpDir);
        }

        if (in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $dbal = new DoctrineDbalStorage($conn, 'pb_p42_');
            $manager = new PageManager($dbal, $this->nullDispatcher());
            $orig = new PageKey('home', 'zh_CN');
            $manager->saveDraft($orig, [new BlockInstance('b1', 'core.cta')]);
            self::assertCount(1, $manager->loadMany([$orig]));
            self::assertNotNull($dbal->load($dbal->listPages()[0]));
        }
    }

    public function testLocalDateTimeParserRejectsImpossibleDatesAndRelativePhrases(): void
    {
        $parser = new LocalDateTimeParser('UTC');

        self::assertFalse($parser->parse('2026-02-30'));
        self::assertFalse($parser->parse('2026-02-31T12:00'));
        self::assertFalse($parser->parse('tomorrow'));
        self::assertFalse($parser->parse('now'));
        self::assertFalse($parser->parse('+1 day'));

        $valid = $parser->parse('2026-06-15', true);
        self::assertInstanceOf(\DateTimeImmutable::class, $valid);
        self::assertSame('2026-06-15 23:59:59', $valid->format('Y-m-d H:i:s'));

        $validDt = $parser->parse('2026-06-15T14:30:00+03:00');
        self::assertInstanceOf(\DateTimeImmutable::class, $validDt);
    }

    public function testBlockTreeDifferPreservesNumericStringBlockIds(): void
    {
        $differ = new BlockTreeDiffer();
        $entries = $differ->diff([], [new BlockInstance('12345', 'core.cta')]);

        self::assertCount(1, $entries);
        self::assertSame('12345', $entries[0]['id']);
    }

    public function testExportPageCommandOutputsRawUnmodifiedJsonWithConsoleTags(): void
    {
        $storage = new InMemoryStorage();
        $key = new PageKey('export_tags');
        $rawText = '<info>Hello</info> <comment>world</comment> <fg=red>boom</> \\<info>';
        $storage->saveDraft($key, [new BlockInstance('b1', 'core.cta', 1, true, ['title' => $rawText])]);

        $cmd = new ExportPageCommand($storage);

        foreach ([true, false] as $decorated) {
            $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, $decorated);
            $code = $cmd->run(new ArrayInput(['pageKey' => $key->toString()]), $output);
            self::assertSame(0, $code);

            $decoded = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($rawText, $decoded['draftBlocks'][0]['data']['title']);
        }
    }

    public function testInMemoryStorageRestoreRevisionEnforcesExpectedVersion(): void
    {
        $manager = new PageManager(new InMemoryStorage(), $this->nullDispatcher());
        $key = new PageKey('mem_rev');
        $manager->publish($key, 'admin', 'v1', [new BlockInstance('b1', 'core.cta')]);
        $manager->saveDraft($key, [new BlockInstance('b2', 'core.cta')]);
        $revs = $manager->listRevisions($key);

        $this->expectException(PageConflictException::class);
        $manager->restoreRevision($key, $revs[0]->id, 'editor', expectedVersion: 1);
    }

    public function testPageRendererWarmPreloadSkipWithUncacheableFirstBlockAndUpgradedChildTags(): void
    {
        $preloadCalls = 0;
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

                return ['ok' => true];
            }

            public function resolve(BlockContext $context): array
            {
                return ['ok' => $context->preloadedData['ok'] ?? false];
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'batch.html.twig';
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
                return ['batch_tag'];
            }
        };

        $childRenderCount = 0;
        $upgradedChild = new class ($childRenderCount) extends AbstractPageBlock implements CacheableBlockInterface, BlockUpgraderInterface {
            public function __construct(public int &$childRenderCount)
            {
            }

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addText('tag', 'Tag', 'v2');
            }

            public function upgrade(array $data, int $fromVersion): array
            {
                $data['tag'] = 'upgraded_tag_v2';

                return $data;
            }

            public function resolve(BlockContext $context): array
            {
                ++$this->childRenderCount;

                return parent::resolve($context);
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'up.html.twig';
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
                return [(string) ($context->block->data['tag'] ?? 'legacy')];
            }
        };

        $container = new class extends AbstractPageBlock implements SlotContainerInterface, CacheableBlockInterface {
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
                return 'wrap.html.twig';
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
                return ['wrap'];
            }
        };

        $banner = new ImageBannerBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.image_banner' => static fn (): ImageBannerBlock => $banner,
                'test.batch' => static fn (): object => $batchBlock,
                'test.up' => static fn (): object => $upgradedChild,
                'test.wrap' => static fn (): object => $container,
            ]),
            [
                'core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Hero'],
                'test.batch' => ['type' => 'test.batch', 'label' => 'Batch', 'group' => 'Content'],
                'test.up' => ['type' => 'test.up', 'label' => 'Up', 'group' => 'Content', 'schemaVersion' => 2],
                'test.wrap' => ['type' => 'test.wrap', 'label' => 'Wrap', 'group' => 'Layout'],
            ],
        );

        $twig = $this->createBundleTwig([
            'batch.html.twig' => '{{ data.ok ? "OK" : "NO" }}',
            'up.html.twig' => '{{ data.tag }}',
            'wrap.html.twig' => '<div>{{ slots.main|default("")|raw }}</div>',
        ]);
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, $cache);
        $key = new PageKey('p42_cache');

        // 1. Uncacheable Block 0 (ImageBannerBlock) must NOT prevent warm-cached Block 1 from skipping preload()
        $blocks = [
            new BlockInstance('ban1', 'core.image_banner', 1, true, ['desktopImage' => '/hero.jpg', 'alt' => 'Hero']),
            new BlockInstance('b1', 'test.batch'),
        ];
        $renderer->renderBlocks($key, $blocks);
        $renderer->renderBlocks($key, $blocks);
        self::assertSame(1, $preloadCalls, 'Second render with warm cache must skip batch preload() even when Block 0 is uncacheable.');

        // 2. Slot child v1 upgraded to v2 must contribute v2 cache tag AND ignore uncacheable block in inactive slot
        $wrapTree = [
            new BlockInstance('w1', 'test.wrap', 1, true, [], [
                'main' => [new BlockInstance('u1', 'test.up', 1, true, ['tag' => 'legacy'])],
                'inactive_third' => [new BlockInstance('f1', 'core.form')],
            ]),
        ];
        $renderer->renderBlocks($key, $wrapTree);
        $renderer->renderBlocks($key, $wrapTree);
        self::assertSame(1, $childRenderCount, 'Container with uncacheable block only in inactive slot should still cache.');

        $cache->invalidateTags(['upgraded_tag_v2']);
        $renderer->renderBlocks($key, $wrapTree);
        self::assertSame(2, $childRenderCount, 'Upgraded child cache tag must be inherited by cached parent container.');
    }

    public function testAudienceVisibilityRuleReadsMainRequestUtmInSubRequests(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('https://shop.example/?utm_campaign=expo2026'));
        $stack->push(Request::create('https://shop.example/_fragment'));

        $rule = new AudienceVisibilityRule(null, $stack);
        $ctx = new BlockContext(new BlockInstance('b1', 'core.cta', visibility: ['utm' => 'expo2026']), new PageKey('home'));
        self::assertTrue($rule->isVisible($ctx));
    }

    public function testBlockSchemaValidatesColorTokenAndPreservesIntSelectDefaults(): void
    {
        $schema = BlockSchema::create()
            ->addField('accent', FieldType::COLOR_TOKEN, 'Accent', 'primary', options: ['choices' => ['Primary' => 'primary', 'Muted' => 'muted']])
            ->addField('cols', FieldType::SELECT, 'Cols', 3, options: ['choices' => ['Two' => 2, 'Three' => 3]]);

        $clean = $schema->sanitizeData(['accent' => 'javascript:evil', 'cols' => '999']);
        self::assertSame('primary', $clean['accent']);
        self::assertSame(3, $clean['cols']);
    }

    public function testPageEditorCopyPageRejectsOver500BlocksAndMetaOnlyImportWorks(): void
    {
        $rawHtml = new RawHtmlBlock(new ContentSanitizer(), allowRawHtml: false);
        $registry = new BlockRegistry(
            new ServiceLocator(['core.raw_html' => static fn (): RawHtmlBlock => $rawHtml]),
            ['core.raw_html' => ['type' => 'core.raw_html', 'label' => 'Raw HTML', 'group' => 'Advanced']],
        );
        $twig = $this->createBundleTwig();
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $manager = new PageManager(new InMemoryStorage(), $this->nullDispatcher());

        $manyBlocks = [];
        for ($i = 0; $i < 502; ++$i) {
            $manyBlocks[] = new BlockInstance('r' . $i, 'core.raw_html', 1, true, ['mode' => 'raw', 'code' => '<script>alert(1)</script>']);
        }
        $manager->saveDraft(new PageKey('huge'), $manyBlocks);

        $editor = new PageEditorComponent($manager, $registry, $renderer, new PageAuditor([]), allowRawHtml: false);
        $editor->mount('huge');
        $editor->copyPage('huge_copy');

        self::assertNotNull($editor->errorMessage);
        self::assertNull($manager->load(new PageKey('huge_copy')), 'copyPage() must never bypass sanitization past 500 blocks.');

        // Meta-only JSON import with unchanged blocks must still update meta and mark dirty
        $editor2 = new PageEditorComponent($manager, $registry, $renderer, new PageAuditor([]), allowRawHtml: false);
        $editor2->mount('small');
        $editor2->importJson(json_encode(['blocks' => [], 'meta' => ['title' => 'New SEO Title']], JSON_THROW_ON_ERROR));
        self::assertSame('New SEO Title', $editor2->getPageMeta()['title']);
        self::assertTrue($editor2->hasUnsavedChanges);
        self::assertNotNull($editor2->flashMessage);
    }

    public function testEntityPickerTruncatesQueryAndPublicFormRespectsAbSplitAndInvalidUtf8(): void
    {
        $picker = new EntityPickerComponent(new EntityPickerRegistry([]));
        $picker->query = str_repeat('a', 500);
        $picker->guardReRender();
        self::assertSame(EntityPickerRegistry::MAX_QUERY_LENGTH, mb_strlen($picker->query));

        // PublicInteractionController A/B splitPercent=0 blocks Variant B form; invalid UTF-8 preserved
        $capturedName = '';
        $dispatcher = new class ($capturedName) implements EventDispatcherInterface {
            public function __construct(public string &$capturedName)
            {
            }

            public function dispatch(object $event): object
            {
                if ($event instanceof PageFormSubmittedEvent) {
                    $this->capturedName = (string) ($event->data['name'] ?? '');
                    $event->markHandled('OK');
                }

                return $event;
            }
        };

        $manager = new PageManager(new InMemoryStorage(), $dispatcher);
        $key = new PageKey('ab_form');
        $formA = new BlockInstance('fa', 'core.form', 1, true, [
            'formName' => 'a',
            'fields' => [['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true]],
        ]);
        $formB = new BlockInstance('fb', 'core.form', 1, true, [
            'formName' => 'b',
            'fields' => [['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true]],
        ]);
        $ab = new BlockInstance('ab1', 'core.ab_test', 1, true, ['experimentKey' => 'hero', 'splitPercent' => 0], [
            'a' => [$formA],
            'b' => [$formB],
        ]);
        $manager->publish($key, 'admin', 'v1', [$ab]);

        $ctrl = new PublicInteractionController($manager, $dispatcher);

        // Variant B is unreachable when splitPercent=0
        $resB = $ctrl->submitForm(Request::create('/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'fb',
            'name' => 'Alice',
        ], [], [], ['HTTP_ACCEPT' => 'application/json']));
        self::assertSame(404, $resB->getStatusCode());

        // Variant A accepts input containing an invalid UTF-8 byte without wiping it to ''
        $resA = $ctrl->submitForm(Request::create('/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'fa',
            'name' => "Ali\xFFce",
        ], [], [], ['HTTP_ACCEPT' => 'application/json']));
        self::assertSame(200, $resA->getStatusCode());
        self::assertNotSame('', $capturedName);
    }

    public function testMobileOnlyImageBannerAndVideoEditorClickablePreview(): void
    {
        $banner = new ImageBannerBlock();
        $video = new VideoBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.image_banner' => static fn (): ImageBannerBlock => $banner,
                'core.video' => static fn (): VideoBlock => $video,
            ]),
            [
                'core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Hero'],
                'core.video' => ['type' => 'core.video', 'label' => 'Video', 'group' => 'Content'],
            ],
        );
        $twig = $this->createBundleTwig();
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $twig->addExtension(new PageBuilderExtension(new PageManager(new InMemoryStorage(), $this->nullDispatcher()), $renderer, new PassThroughImageResolver()));

        $bannerHtml = $renderer->renderBlocks(new PageKey('mob_banner'), [
            new BlockInstance('ib1', 'core.image_banner', 1, true, ['desktopImage' => '', 'mobileImage' => '/uploads/mob.jpg', 'alt' => 'Mob']),
        ]);
        self::assertStringContainsString('/uploads/mob.jpg', $bannerHtml);

        $videoEditorHtml = $renderer->renderBlocks(new PageKey('vid_ed'), [
            new BlockInstance('v1', 'core.video', 1, true, ['url' => 'https://youtube.com/watch?v=dQw4w9WgXcQ']),
        ], isEditor: true);
        self::assertStringContainsString('<div class="pb-video-facade">', $videoEditorHtml);
        self::assertStringNotContainsString('<button', $videoEditorHtml);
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
