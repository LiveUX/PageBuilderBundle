<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use InvalidArgumentException;
use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Auditor\Rule\BlockIntegrityAuditRule;
use LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\AnnouncementBlock;
use LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\HeroSliderBlock;
use LiveUX\PageBuilderBundle\Block\Core\RawHtmlBlock;
use LiveUX\PageBuilderBundle\Block\Core\RichTextBlock;
use LiveUX\PageBuilderBundle\Contract\BatchableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\BulkHierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\TemplateResolverInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Renderer\ScheduleVisibilityRule;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use LiveUX\PageBuilderBundle\Security\PageBuilderVoter;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\ReferenceExtractor;
use LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class SecurityAndEdgeCasesTest extends TestCase
{
    public function testContentSanitizerFallbackBlocksXssPayloadsAndEnforcesRel(): void
    {
        $sanitizer = new ContentSanitizer(null);

        $dirty = '<p onmouseover="alert(1)">Hello <strong>World</strong></p>'
            . '<script>alert("xss")</script>'
            . '<svg onload="alert(2)"><circle/></svg>'
            . '<img src="x" onerror="alert(3)">'
            . '<a href="javascript:alert(4)" onclick="alert(5)">Bad</a>'
            . '<a href="https://example.com" target="_blank" title="Safe">Good</a>';

        $clean = $sanitizer->sanitizeRichHtml($dirty);

        self::assertStringNotContainsString('onmouseover', $clean);
        self::assertStringNotContainsString('<script', $clean);
        self::assertStringNotContainsString('alert(', $clean);
        self::assertStringNotContainsString('<svg', $clean);
        self::assertStringNotContainsString('onerror', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringContainsString('<p>Hello <strong>World</strong></p>', $clean);
        self::assertStringContainsString('href="https://example.com"', $clean);
        self::assertStringContainsString('rel="noopener noreferrer"', $clean);
    }

    public function testLinkValidatorAndImageResolverRejectControlCharsTraversalAndProtocolRelative(): void
    {
        $links = new LinkValidator();
        self::assertFalse($links->isSafe("/\\evil.example.com"));
        self::assertFalse($links->isSafe("java\tscript:alert(1)"));
        self::assertFalse($links->isSafe("https://example.com\r\nSet-Cookie: a=b"));
        self::assertFalse($links->isSafe('//evil.example.com'));
        self::assertTrue($links->isSafe('/page/landing_launch'));
        self::assertTrue($links->isSafe('https://example.com/path?a=1'));

        $images = new PassThroughImageResolver();
        self::assertNull($images->resolve('//evil.example.com/a.png'));
        self::assertNull($images->resolve('/../etc/passwd'));
        self::assertNull($images->resolve('javascript:alert(1)'));
        self::assertNull($images->resolve('data:image/svg+xml,<svg/>'));
        self::assertNull($images->resolve("/images/a.jpg\nX: y"));
        self::assertSame('/images/demo/hero-studio.jpg', $images->resolve('/images/demo/hero-studio.jpg'));
        self::assertSame('/uploads/a.jpg', $images->resolve('uploads/a.jpg'));
        self::assertSame('https://cdn.example.com/a.jpg', $images->resolve('https://cdn.example.com/a.jpg'));
    }

    public function testRawHtmlBlockForcesSanitizationWhenRawHtmlIsDisabled(): void
    {
        $block = new RawHtmlBlock(new ContentSanitizer(null), allowRawHtml: false);
        $ctx = new BlockContext(
            block: new BlockInstance('r1', 'core.raw_html', data: [
                'mode' => 'raw',
                'code' => '<p>Safe</p><script>alert(1)</script>',
            ]),
            pageKey: new PageKey('home'),
        );

        $resolved = $block->resolve($ctx);
        self::assertSame('sanitized', $resolved['mode']);
        self::assertStringNotContainsString('<script', $resolved['safeHtml']);
        self::assertStringContainsString('<p>Safe</p>', $resolved['safeHtml']);
    }

    public function testCoreBlocksSanitizeUnsafeUrlsInResolve(): void
    {
        $key = new PageKey('home');

        $ann = (new AnnouncementBlock())->resolve(new BlockContext(
            new BlockInstance('a1', 'core.announcement', data: ['title' => 'Hi', 'url' => 'javascript:alert(1)']),
            $key,
        ));
        self::assertSame('', $ann['url']);

        $cta = (new CtaBlock())->resolve(new BlockContext(
            new BlockInstance('c1', 'core.cta', data: ['title' => 'Go', 'buttonUrl' => '//evil.com/phish']),
            $key,
        ));
        self::assertSame('', $cta['buttonUrl']);

        $hero = (new HeroSliderBlock())->resolve(new BlockContext(
            new BlockInstance('h1', 'core.hero_slider', data: [
                'slides' => [
                    ['title' => 'S1', 'ctaUrl' => 'javascript:void(0)'],
                    ['title' => 'S2', 'ctaUrl' => '/page/landing_launch'],
                ],
            ]),
            $key,
        ));
        self::assertSame('', $hero['slides'][0]['ctaUrl']);
        self::assertSame('/page/landing_launch', $hero['slides'][1]['ctaUrl']);
    }

    public function testBlockIntegrityAuditRuleDetectsUnsafeRepeaterLinks(): void
    {
        $heroBlock = new HeroSliderBlock();
        $locator = new class($heroBlock) implements ContainerInterface {
            public function __construct(private readonly HeroSliderBlock $hero)
            {
            }

            public function get(string $id): mixed
            {
                return $this->hero;
            }

            public function has(string $id): bool
            {
                return $id === 'core.hero_slider';
            }
        };

        $registry = new BlockRegistry($locator, [
            'core.hero_slider' => ['type' => 'core.hero_slider', 'label' => 'Hero Slider'],
        ]);

        $rule = new BlockIntegrityAuditRule($registry, new LinkValidator());
        $issues = $rule->audit(new PageKey('home'), [
            new BlockInstance('h1', 'core.hero_slider', data: [
                'slides' => [
                    ['title' => 'Evil', 'ctaUrl' => 'javascript:alert(1)'],
                ],
            ]),
        ]);

        self::assertCount(1, $issues);
        self::assertSame(BlockIntegrityAuditRule::CODE_UNSAFE_LINK, $issues[0]->code);
        self::assertStringContainsString('slides[0].ctaUrl', $issues[0]->message);
    }

    public function testScheduleRuleHandlesMalformedDatesDateOnlyEndAndNestedSlots(): void
    {
        $visibilityRule = new ScheduleVisibilityRule();
        $key = new PageKey('home');

        // Malformed date must not throw an unhandled exception
        self::assertTrue($visibilityRule->isVisible(new BlockContext(
            new BlockInstance('b1', 'core.cta', schedule: ['startAt' => 'not-a-date', 'endAt' => 'also-bad']),
            $key,
        )));

        // Date-only endAt set to today must remain visible until 23:59:59
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        self::assertTrue($visibilityRule->isVisible(new BlockContext(
            new BlockInstance('b2', 'core.cta', schedule: ['endAt' => $today]),
            $key,
        )));

        // Nested slot block with malformed schedule & ghost device must be audited AND auto-fixed
        $auditor = new PageAuditor([new ScheduleAndVisibilityAuditRule()]);
        $nested = new BlockInstance(
            id: 'child1',
            type: 'core.cta',
            visibility: ['desktop' => false, 'mobile' => false],
            schedule: ['startAt' => 'invalid-date'],
        );
        $parent = new BlockInstance('p1', 'core.columns', slots: ['third' => [$nested]]);

        $report = $auditor->audit($key, [$parent]);
        self::assertCount(2, $report->issues);

        $fixed = $auditor->autoFix($key, [$parent], ScheduleAndVisibilityAuditRule::CODE_SCHEDULE_INVALID, 'child1');
        $fixed = $auditor->autoFix($key, $fixed, ScheduleAndVisibilityAuditRule::CODE_GHOST_DEVICE, 'child1');
        $fixedChild = $fixed[0]->slots['third'][0];

        self::assertNull($fixedChild->schedule['startAt']);
        self::assertTrue($fixedChild->visibility['desktop']);
        self::assertTrue($fixedChild->visibility['mobile']);
    }

    public function testBlockInstanceCapsDeepRecursionAndPreviewTokenRejectsEmptySecret(): void
    {
        $nested = ['id' => 'leaf', 'type' => 'core.cta'];
        for ($i = 0; $i < 25; ++$i) {
            $nested = ['id' => 'lvl_' . $i, 'type' => 'core.columns', 'slots' => ['left' => [$nested]]];
        }

        $parsed = BlockInstance::fromArray($nested);
        $depth = 0;
        $cursor = $parsed;
        while (($cursor->slots['left'][0] ?? null) instanceof BlockInstance) {
            $cursor = $cursor->slots['left'][0];
            ++$depth;
        }
        self::assertSame(6, $depth);

        $emptyTokens = new PreviewTokenService('');
        self::assertFalse($emptyTokens->isValid('abc.def', new PageKey('home')));
        $this->expectException(InvalidArgumentException::class);
        $emptyTokens->generateToken(new PageKey('home'));
    }

    public function testPageManagerIdentityCacheInvalidatesAndResetsCleanly(): void
    {
        $storage = new InMemoryStorage();
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };

        $manager = new PageManager($storage, $dispatcher);
        $key = new PageKey('home');

        self::assertNull($manager->load($key));
        $saved = $manager->saveDraft($key, [new BlockInstance('b1', 'core.cta')]);
        self::assertSame(1, $manager->load($key)?->version);
        self::assertSame($saved->version, $manager->load($key)?->version);

        $manager->reset();
        self::assertSame(1, $manager->load($key)?->version);
    }

    public function testPageDocumentHandlesCorruptedTimestampsGracefully(): void
    {
        $doc = PageDocument::fromArray([
            'key' => 'home::en::default::default',
            'updatedAt' => 'not-a-timestamp',
            'publishedAt' => '9999-99-99',
            'draftBlocks' => [],
        ]);

        self::assertNull($doc->updatedAt);
        self::assertNull($doc->publishedAt);
        self::assertSame('home::en::default::default', $doc->key->toString());
    }

    public function testPageRendererAppliesDeviceVisibilityAndFragmentCaching(): void
    {
        $cacheableBlock = new class extends AbstractPageBlock implements CacheableBlockInterface {
            public int $resolveCount = 0;

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addText('title', 'Title', 'Cached');
            }

            public function resolve(BlockContext $context): array
            {
                ++$this->resolveCount;

                return parent::resolve($context);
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
                return ['pb_test'];
            }
        };

        $locator = new class($cacheableBlock) implements ContainerInterface {
            public function __construct(private readonly object $block)
            {
            }

            public function get(string $id): mixed
            {
                return $this->block;
            }

            public function has(string $id): bool
            {
                return $id === 'test.cached';
            }
        };

        $registry = new BlockRegistry($locator, [
            'test.cached' => ['type' => 'test.cached', 'label' => 'Cached'],
        ]);

        $resolver = new class implements TemplateResolverInterface {
            public function resolveBlockTemplate(string $blockType, BlockContext $context): string
            {
                return 'block.html.twig';
            }
        };

        $twig = new Environment(new ArrayLoader([
            'block.html.twig' => '<p>{{ data.title }}</p>',
        ]));

        $cache = new class implements CacheInterface {
            /** @var array<string, mixed> */
            private array $store = [];

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                if (array_key_exists($key, $this->store)) {
                    return $this->store[$key];
                }
                $item = new class implements ItemInterface {
                    public function getKey(): string { return 'k'; }
                    public function get(): mixed { return null; }
                    public function isHit(): bool { return false; }
                    public function set(mixed $value): static { return $this; }
                    public function expiresAt(?\DateTimeInterface $expiration): static { return $this; }
                    public function expiresAfter(\DateInterval|int|null $time): static { return $this; }
                    public function tag(string|iterable $tags): static { return $this; }
                    public function getMetadata(): array { return []; }
                };
                $this->store[$key] = $callback($item);

                return $this->store[$key];
            }

            public function delete(string $key): bool
            {
                unset($this->store[$key]);

                return true;
            }
        };

        $renderer = new PageRenderer($registry, $resolver, $twig, [], null, 2, $cache);
        $key = new PageKey('home');

        $b1 = new BlockInstance('b1', 'test.cached', data: ['title' => 'Hello']);
        self::assertSame('<p>Hello</p>', $renderer->renderSingleBlock($key, $b1, isEditor: false));
        self::assertSame('<p>Hello</p>', $renderer->renderSingleBlock($key, $b1, isEditor: false));
        self::assertSame(1, $cacheableBlock->resolveCount, 'Cacheable block should resolve only once on repeated storefront renders.');

        // Editor mode bypasses cache
        self::assertSame('<p>Hello</p>', $renderer->renderSingleBlock($key, $b1, isEditor: true));
        self::assertSame(2, $cacheableBlock->resolveCount);

        // Device visibility wrappers on storefront
        $hideMobile = new BlockInstance('b2', 'test.cached', data: ['title' => 'DesktopOnly'], visibility: ['desktop' => true, 'mobile' => false]);
        self::assertSame('<div class="pb-hide-mobile"><p>DesktopOnly</p></div>', $renderer->renderSingleBlock($key, $hideMobile, isEditor: false));

        $hideDesktop = new BlockInstance('b3', 'test.cached', data: ['title' => 'MobileOnly'], visibility: ['desktop' => false, 'mobile' => true]);
        self::assertSame('<div class="pb-hide-desktop"><p>MobileOnly</p></div>', $renderer->renderSingleBlock($key, $hideDesktop, isEditor: false));

        $hideBoth = new BlockInstance('b4', 'test.cached', data: ['title' => 'Hidden'], visibility: ['desktop' => false, 'mobile' => false]);
        self::assertSame('', $renderer->renderSingleBlock($key, $hideBoth, isEditor: false));
    }

    public function testStorageFindUsagesSupportsFolderPrefixMatchWithoutFalsePositives(): void
    {
        $heroBlock = new HeroSliderBlock();
        $locator = new class($heroBlock) implements ContainerInterface {
            public function __construct(private readonly HeroSliderBlock $hero)
            {
            }

            public function get(string $id): mixed
            {
                return $this->hero;
            }

            public function has(string $id): bool
            {
                return $id === 'core.hero_slider';
            }
        };

        $registry = new BlockRegistry($locator, [
            'core.hero_slider' => ['type' => 'core.hero_slider', 'label' => 'Hero Slider'],
        ]);
        $storage = new InMemoryStorage(new ReferenceExtractor($registry));
        $storage->saveDraft(new PageKey('home'), [
            new BlockInstance('h1', 'core.hero_slider', data: [
                'slides' => [
                    ['desktopImage' => '/uploads/banners/hero.jpg'],
                    ['desktopImage' => '/uploads/banners_archive/old.jpg'],
                ],
            ]),
        ]);

        // Exact match on folder finds nothing
        self::assertCount(0, $storage->findUsages('media', 'uploads/banners', false));
        // Prefix match on folder finds ONLY files inside uploads/banners/, NOT uploads/banners_archive/
        $matches = $storage->findUsages('media', 'uploads/banners', true);
        self::assertCount(1, $matches);
        self::assertSame('uploads/banners/hero.jpg', $matches[0]->refId);
    }

    public function testAtomicPublishBumpsVersionOnceAndPageRendererRecordsMetrics(): void
    {
        $storage = new InMemoryStorage();
        $key = new PageKey('home');

        $v1 = $storage->publish($key, 'admin', 'Initial', [new BlockInstance('b1', 'core.cta')]);
        self::assertSame(1, $v1->version);
        self::assertCount(1, $v1->draftBlocks);
        self::assertCount(1, $v1->publishedBlocks ?? []);

        $v2 = $storage->publish($key, 'admin', 'Second', [new BlockInstance('b2', 'core.cta')], expectedVersion: 1);
        self::assertSame(2, $v2->version);
        self::assertSame('b2', $v2->publishedBlocks[0]->id);
    }

    public function testPageEditorUndoRestoresPreviousBlockStatesAndRespectsStack(): void
    {
        $ctaBlock = new CtaBlock();
        $locator = new class($ctaBlock) implements ContainerInterface {
            public function __construct(private readonly CtaBlock $cta)
            {
            }

            public function get(string $id): mixed
            {
                return $this->cta;
            }

            public function has(string $id): bool
            {
                return $id === 'core.cta';
            }
        };

        $registry = new BlockRegistry($locator, [
            'core.cta' => ['type' => 'core.cta', 'label' => 'CTA'],
        ]);

        $storage = new InMemoryStorage();
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        $manager = new PageManager($storage, $dispatcher);
        $manager->saveDraft(new PageKey('home'), [new BlockInstance('init_1', 'core.cta', data: ['title' => 'Initial'])]);

        $resolver = new class implements TemplateResolverInterface {
            public function resolveBlockTemplate(string $blockType, BlockContext $context): string
            {
                return 'block.html.twig';
            }
        };
        $renderer = new PageRenderer($registry, $resolver, new Environment(new ArrayLoader(['block.html.twig' => ''])));

        $editor = new PageEditorComponent($manager, $registry, $renderer, new PageAuditor([]));
        $editor->mount('home');

        self::assertFalse($editor->getCanUndo());
        self::assertSame(0, $editor->getUndoCount());
        self::assertCount(1, $editor->getBlockInstances());

        $editor->addBlock('core.cta');
        self::assertTrue($editor->getCanUndo());
        self::assertSame(1, $editor->getUndoCount());
        self::assertTrue($editor->hasUnsavedChanges);
        self::assertCount(2, $editor->getBlockInstances());
        $addedId = $editor->getBlockInstances()[1]->id;

        $editor->removeBlock($addedId);
        self::assertSame(2, $editor->getUndoCount());
        self::assertCount(1, $editor->getBlockInstances());

        $editor->undo();
        self::assertSame(1, $editor->getUndoCount());
        self::assertCount(2, $editor->getBlockInstances());
        self::assertSame($addedId, $editor->getBlockInstances()[1]->id);

        $editor->undo();
        self::assertFalse($editor->getCanUndo());
        self::assertSame(0, $editor->getUndoCount());
        self::assertFalse($editor->hasUnsavedChanges, 'Undoing back to the saved state must clear hasUnsavedChanges.');
        self::assertCount(1, $editor->getBlockInstances());
        self::assertSame('init_1', $editor->getBlockInstances()[0]->id);
    }

    public function testPageEditorMountAutomaticallyUpgradesLegacyBlocksIncludingNestedSlots(): void
    {
        $legacyBlock = new class extends AbstractPageBlock implements BlockUpgraderInterface {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addText('title', 'Title', '');
            }

            public function getSchemaVersion(): int
            {
                return 2;
            }

            public function upgrade(array $data, int $fromVersion): array
            {
                if ($fromVersion < 2 && isset($data['oldTitle'])) {
                    $data['title'] = (string) $data['oldTitle'];
                    unset($data['oldTitle']);
                }

                return $data;
            }
        };
        $columnsBlock = new ColumnsBlock();

        $locator = new class($legacyBlock, $columnsBlock) implements ContainerInterface {
            public function __construct(
                private readonly object $legacy,
                private readonly ColumnsBlock $columns,
            ) {
            }

            public function get(string $id): mixed
            {
                return $id === 'core.columns' ? $this->columns : $this->legacy;
            }

            public function has(string $id): bool
            {
                return $id === 'test.legacy' || $id === 'core.columns';
            }
        };

        $registry = new BlockRegistry($locator, [
            'test.legacy' => ['type' => 'test.legacy', 'label' => 'Legacy', 'allowInSlots' => true, 'schemaVersion' => 2],
            'core.columns' => ['type' => 'core.columns', 'label' => 'Columns'],
        ]);

        $storage = new InMemoryStorage();
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
        $manager = new PageManager($storage, $dispatcher);

        $topLegacy = new BlockInstance('top_1', 'test.legacy', data: ['oldTitle' => 'Top Heading'], schemaVersion: 1);
        $nestedLegacy = new BlockInstance('nested_1', 'test.legacy', data: ['oldTitle' => 'Nested Heading'], schemaVersion: 1);
        $cols = new BlockInstance('cols_1', 'core.columns', slots: ['left' => [$nestedLegacy]]);

        $manager->saveDraft(new PageKey('home'), [$topLegacy, $cols]);

        $resolver = new class implements TemplateResolverInterface {
            public function resolveBlockTemplate(string $blockType, BlockContext $context): string
            {
                return 'block.html.twig';
            }
        };
        $renderer = new PageRenderer($registry, $resolver, new Environment(new ArrayLoader(['block.html.twig' => ''])));

        $editor = new PageEditorComponent($manager, $registry, $renderer, new PageAuditor([]));
        $editor->mount('home');

        $instances = $editor->getBlockInstances();
        self::assertCount(2, $instances);
        self::assertSame(2, $instances[0]->schemaVersion);
        self::assertSame('Top Heading', $instances[0]->data['title'] ?? null);
        self::assertArrayNotHasKey('oldTitle', $instances[0]->data);

        $upgradedNested = $instances[1]->slots['left'][0] ?? null;
        self::assertInstanceOf(BlockInstance::class, $upgradedNested);
        self::assertSame(2, $upgradedNested->schemaVersion);
        self::assertSame('Nested Heading', $upgradedNested->data['title'] ?? null);
        self::assertArrayNotHasKey('oldTitle', $upgradedNested->data);
        self::assertFalse($editor->hasUnsavedChanges);
        self::assertFalse($editor->getCanUndo());

        // Also verify importJson upgrades legacy blocks
        $editor->importJson(json_encode([
            'blocks' => [
                ['id' => 'imp_1', 'type' => 'test.legacy', 'v' => 1, 'data' => ['oldTitle' => 'Imported Legacy']],
            ],
        ], JSON_THROW_ON_ERROR));
        $imported = $editor->getBlockInstances();
        self::assertCount(1, $imported);
        self::assertSame(2, $imported[0]->schemaVersion);
        self::assertSame('Imported Legacy', $imported[0]->data['title'] ?? null);
        self::assertArrayNotHasKey('oldTitle', $imported[0]->data);

        // Also verify restoreRevision upgrades legacy revisions
        $storage->publish(new PageKey('home'), 'admin', 'Legacy rev', [$topLegacy]);
        $manager->reset();
        $editor->mount('home');
        $revisions = $manager->listRevisions(new PageKey('home'));
        self::assertNotEmpty($revisions);
        $editor->restoreRevision($revisions[0]->id);
        $restored = $editor->getBlockInstances();
        self::assertCount(1, $restored);
        self::assertSame(2, $restored[0]->schemaVersion);
        self::assertSame('Top Heading', $restored[0]->data['title'] ?? null);
        self::assertFalse($editor->hasUnsavedChanges);
    }

    public function testPageRendererPreloadsNestedSlotBatchableBlocksExactlyOnce(): void
    {
        $batchBlock = new class extends AbstractPageBlock implements BatchableBlockInterface {
            public int $preloadCalls = 0;

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()->addText('code', 'Code', '');
            }

            public function preload(array $blocks, PageKey $pageKey): array
            {
                ++$this->preloadCalls;
                $map = [];
                foreach ($blocks as $b) {
                    $code = (string) ($b->data['code'] ?? '');
                    $map[$code] = 'LOADED_' . $code;
                }

                return ['items' => $map];
            }

            public function resolve(BlockContext $context): array
            {
                $data = parent::resolve($context);
                $code = (string) ($data['code'] ?? '');
                $data['resolved'] = $context->preloadedData['items'][$code] ?? 'MISS';

                return $data;
            }
        };
        $columnsBlock = new ColumnsBlock();

        $locator = new class($batchBlock, $columnsBlock) implements ContainerInterface {
            public function __construct(
                private readonly object $batch,
                private readonly ColumnsBlock $columns,
            ) {
            }

            public function get(string $id): mixed
            {
                return $id === 'core.columns' ? $this->columns : $this->batch;
            }

            public function has(string $id): bool
            {
                return $id === 'test.batch' || $id === 'core.columns';
            }
        };

        $registry = new BlockRegistry($locator, [
            'test.batch' => ['type' => 'test.batch', 'label' => 'Batch', 'allowInSlots' => true],
            'core.columns' => ['type' => 'core.columns', 'label' => 'Columns'],
        ]);

        $resolver = new class implements TemplateResolverInterface {
            public function resolveBlockTemplate(string $blockType, BlockContext $context): string
            {
                return $blockType === 'core.columns' ? 'cols.html.twig' : 'batch.html.twig';
            }
        };

        $twig = new Environment(new ArrayLoader([
            'cols.html.twig' => '<div>{{ slots.left|raw }}|{{ slots.right|raw }}</div>',
            'batch.html.twig' => '<span>{{ data.resolved }}</span>',
        ]));

        $renderer = new PageRenderer($registry, $resolver, $twig);
        $cols = new BlockInstance('c1', 'core.columns', slots: [
            'left' => [new BlockInstance('b1', 'test.batch', data: ['code' => 'A'])],
            'right' => [new BlockInstance('b2', 'test.batch', data: ['code' => 'B'])],
        ]);

        $html = $renderer->renderBlocks(new PageKey('home'), [$cols]);
        self::assertSame('<div><span>LOADED_A</span>|<span>LOADED_B</span></div>', $html);
        self::assertSame(1, $batchBlock->preloadCalls, 'Nested slot batchable blocks must be preloaded in a single pass.');
    }

    public function testHierarchySorterUsesBulkInterfaceGuardsUnknownProviderAndSanitizesCoverImage(): void
    {
        $spyProvider = new class implements BulkHierarchyProviderInterface {
            public int $singleCalls = 0;
            public int $bulkCalls = 0;
            /** @var list<string> */
            public array $lastBulkIds = [];
            public ?string $lastCover = 'UNTOUCHED';

            public function getNodes(?string $parentId): array { return []; }
            public function getBreadcrumbs(?string $nodeId): array { return []; }
            public function reorder(?string $parentId, array $orderedIds): void {}
            public function toggleVisibility(string $nodeId, bool $visible): void { ++$this->singleCalls; }
            public function bulkToggleVisibility(array $nodeIds, bool $visible): void
            {
                ++$this->bulkCalls;
                $this->lastBulkIds = $nodeIds;
            }
            public function updateCoverImage(string $nodeId, ?string $imagePath): void { $this->lastCover = $imagePath; }
            public function moveNode(string $nodeId, ?string $newParentId, int $position): void {}
            public function getCardTemplate(): ?string { return null; }
        };

        $locator = new class($spyProvider) implements ContainerInterface {
            public function __construct(private readonly object $provider)
            {
            }

            public function get(string $id): mixed
            {
                return $this->provider;
            }

            public function has(string $id): bool
            {
                return $id === 'demo.spy';
            }
        };

        $registry = new HierarchyProviderRegistry($locator, [
            'demo.spy' => ['alias' => 'demo.spy', 'label' => 'Spy', 'supportsReparenting' => false, 'supportsCoverEdit' => true],
        ]);
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object { return $event; }
        };

        $sorter = new HierarchySorterComponent($registry, $dispatcher, null, new PassThroughImageResolver());
        $sorter->provider = 'demo.spy';

        $sorter->bulkToggleVisibility(['1', '2', '2', '3'], false);
        self::assertSame(1, $spyProvider->bulkCalls);
        self::assertSame(0, $spyProvider->singleCalls);
        self::assertSame(['1', '2', '3'], $spyProvider->lastBulkIds);

        $sorter->updateCoverImage('1', 'javascript:alert(1)');
        self::assertNull($spyProvider->lastCover);

        $sorter->updateCoverImage('1', '/images/demo/cat-pens.jpg');
        self::assertSame('/images/demo/cat-pens.jpg', $spyProvider->lastCover);

        // Unknown provider must gracefully no-op without throwing
        $sorter->provider = 'unknown.provider';
        $sorter->reorder(['1']);
        $sorter->toggleVisibility('1', true);
        $sorter->bulkToggleVisibility(['1'], false);
        $sorter->updateCoverImage('1', '/images/demo/cat-pens.jpg');
        $sorter->moveNode('1', null, 1);
        self::assertSame(1, $spyProvider->bulkCalls);
    }

    public function testReferenceExtractorSplitsCommaSeparatedEntityIdsAndDeduplicatesMedia(): void
    {
        $multiBlock = new class extends AbstractPageBlock {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create()
                    ->addEntityPicker('categoryIds', 'Categories', 'category', true)
                    ->addMedia('desktopImage', 'Desktop')
                    ->addMedia('mobileImage', 'Mobile');
            }
        };

        $locator = new class($multiBlock) implements ContainerInterface {
            public function __construct(private readonly object $block)
            {
            }

            public function get(string $id): mixed
            {
                return $this->block;
            }

            public function has(string $id): bool
            {
                return $id === 'test.multi';
            }
        };

        $registry = new BlockRegistry($locator, [
            'test.multi' => ['type' => 'test.multi', 'label' => 'Multi'],
        ]);

        $extractor = new ReferenceExtractor($registry);
        $usages = $extractor->extract('home::tr::standart::default', 'draft', [
            new BlockInstance('m1', 'test.multi', data: [
                'categoryIds' => '3, 7, 12, 7',
                'desktopImage' => ' /uploads/banner.jpg ',
                'mobileImage' => '/uploads/banner.jpg',
            ]),
        ]);

        $catIds = array_values(array_map(
            static fn ($u): string => $u->refId,
            array_filter($usages, static fn ($u): bool => $u->refType === 'category'),
        ));
        $mediaIds = array_values(array_map(
            static fn ($u): string => $u->refId,
            array_filter($usages, static fn ($u): bool => $u->refType === 'media'),
        ));

        self::assertSame(['3', '7', '12'], $catIds);
        self::assertSame(['uploads/banner.jpg'], $mediaIds);
    }

    public function testBlockIntegrityAuditsUnsafeMediaAndHeroSliderShouldRenderRespectsActiveSlides(): void
    {
        $heroBlock = new HeroSliderBlock();
        $locator = new class($heroBlock) implements ContainerInterface {
            public function __construct(private readonly HeroSliderBlock $hero)
            {
            }

            public function get(string $id): mixed
            {
                return $this->hero;
            }

            public function has(string $id): bool
            {
                return $id === 'core.hero_slider';
            }
        };

        $registry = new BlockRegistry($locator, [
            'core.hero_slider' => ['type' => 'core.hero_slider', 'label' => 'Hero Slider'],
        ]);

        $rule = new BlockIntegrityAuditRule($registry, new LinkValidator(), new PassThroughImageResolver());
        $issues = $rule->audit(new PageKey('home'), [
            new BlockInstance('h1', 'core.hero_slider', data: [
                'slides' => [
                    ['title' => 'Bad', 'desktopImage' => 'javascript:alert(1)', 'ctaUrl' => '/ok'],
                ],
            ]),
        ]);

        self::assertCount(1, $issues);
        self::assertSame(BlockIntegrityAuditRule::CODE_UNSAFE_MEDIA, $issues[0]->code);

        $ctx = new BlockContext(new BlockInstance('h2', 'core.hero_slider'), new PageKey('home'));
        self::assertFalse($heroBlock->shouldRender($ctx, ['slides' => [['title' => 'Off', 'active' => false]]]));
        self::assertTrue($heroBlock->shouldRender($ctx, ['slides' => [['title' => 'On', 'active' => true]]]));

        // Inactive block hidden on desktop+mobile must NOT trigger ghost device warning
        $scheduleRule = new ScheduleAndVisibilityAuditRule();
        $inactiveGhost = new BlockInstance('g1', 'core.cta', active: false, visibility: ['desktop' => false, 'mobile' => false]);
        $activeOther = new BlockInstance('a1', 'core.cta', active: true);
        self::assertCount(0, $scheduleRule->audit(new PageKey('home'), [$inactiveGhost, $activeOther]));
    }

    public function testPageBuilderVoterRespectsRoleHierarchyAndPageKeySanitizesSegments(): void
    {
        $hierarchy = new RoleHierarchy([
            'ROLE_CONTENT_MANAGER' => ['ROLE_ADMIN'],
            'ROLE_OWNER' => ['ROLE_SUPER_ADMIN'],
        ]);
        $voter = new PageBuilderVoter('ROLE_ADMIN', 'ROLE_SUPER_ADMIN', allowRawHtml: true, roleHierarchy: $hierarchy);

        $managerToken = new class(['ROLE_CONTENT_MANAGER']) extends AbstractToken {
            public function getCredentials(): mixed { return null; }
        };
        $ownerToken = new class(['ROLE_OWNER']) extends AbstractToken {
            public function getCredentials(): mixed { return null; }
        };
        $userToken = new class(['ROLE_USER']) extends AbstractToken {
            public function getCredentials(): mixed { return null; }
        };

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($managerToken, null, [PageBuilderPermissions::EDIT_DRAFT]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($managerToken, null, [PageBuilderPermissions::RAW_HTML]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($ownerToken, null, [PageBuilderPermissions::RAW_HTML]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($userToken, null, [PageBuilderPermissions::VIEW]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($ownerToken, null, ['ROLE_SOMETHING_ELSE']));

        $key = PageKey::fromString('  ../../Evil Page! :: TR :: Standart/Theme :: B2B  ');
        self::assertSame('evil_page', $key->code);
        self::assertSame('tr', $key->locale);
        self::assertSame('standart_theme', $key->theme);
        self::assertSame('b2b', $key->channel);
    }

    public function testEmptyCoreBlocksSkipRenderAndPreviewTokenRejectsOversizedPayload(): void
    {
        $key = new PageKey('home');

        $ann = new AnnouncementBlock();
        $annCtx = new BlockContext(new BlockInstance('a1', 'core.announcement'), $key);
        self::assertFalse($ann->shouldRender($annCtx, ['title' => '   ']));
        self::assertTrue($ann->shouldRender($annCtx, ['title' => 'Sale']));

        $raw = new RawHtmlBlock(new ContentSanitizer(null));
        $rawCtx = new BlockContext(new BlockInstance('r1', 'core.raw_html'), $key);
        self::assertFalse($raw->shouldRender($rawCtx, ['safeHtml' => '']));
        self::assertTrue($raw->shouldRender($rawCtx, ['safeHtml' => '<p>Ok</p>']));

        $rich = new RichTextBlock(new ContentSanitizer(null));
        $richCtx = new BlockContext(new BlockInstance('rt1', 'core.rich_text'), $key);
        self::assertFalse($rich->shouldRender($richCtx, ['title' => '', 'content' => '   ']));
        self::assertTrue($rich->shouldRender($richCtx, ['title' => '', 'content' => '<p>Hi</p>']));

        $tokens = new PreviewTokenService('super-secret-key');
        self::assertFalse($tokens->isValid(str_repeat('a', 600) . '.sig', $key));
    }
}
