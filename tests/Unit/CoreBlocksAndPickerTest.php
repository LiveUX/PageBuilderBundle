<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\CountdownBlock;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\FaqBlock;
use LiveUX\PageBuilderBundle\Block\Core\ImageBannerBlock;
use LiveUX\PageBuilderBundle\Block\Core\VideoBlock;
use LiveUX\PageBuilderBundle\Command\DoctorCommand;
use LiveUX\PageBuilderBundle\Contract\CacheVaryingBlockInterface;
use LiveUX\PageBuilderBundle\Contract\EntityPickerProviderInterface;
use LiveUX\PageBuilderBundle\Contract\TemplateResolverInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\EntityPickerRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Renderer\ScheduleVisibilityRule;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Twig\Components\EntityPickerComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\UX\LiveComponent\LiveResponder;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class CoreBlocksAndPickerTest extends TestCase
{
    public function testBlockSchemaSupportsDateTimeField(): void
    {
        $fields = BlockSchema::create()->addDateTime('endsAt', 'Ends', '2026-12-31T23:59')->getFields();

        self::assertCount(1, $fields);
        self::assertSame(FieldType::DATETIME, $fields[0]->type);
        self::assertSame('2026-12-31T23:59', $fields[0]->default);
    }

    public function testFaqBlockDropsEmptyItemsAndEmitsScriptSafeJsonLd(): void
    {
        $data = (new FaqBlock())->resolve($this->ctx('core.faq', [
            'items' => [
                ['question' => 'Safe?', 'answer' => '</script><script>alert(1)</script>'],
                ['question' => '', 'answer' => 'orphan'],
                ['question' => 'No answer', 'answer' => '   '],
            ],
        ]));

        self::assertCount(1, $data['items']);
        self::assertIsString($data['jsonLd']);
        self::assertStringNotContainsString('<', $data['jsonLd']);
        self::assertStringContainsString('FAQPage', $data['jsonLd']);

        $noSchema = (new FaqBlock())->resolve($this->ctx('core.faq', ['emitSchema' => false]));
        self::assertNull($noSchema['jsonLd']);
    }

    public function testVideoBlockOnlyBuildsEmbedsFromValidatedProviderIds(): void
    {
        $video = new VideoBlock(imageUrlResolver: new PassThroughImageResolver());
        $parse = fn (string $url): array => $video->resolve($this->ctx('core.video', ['url' => $url]));

        $yt = $parse('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10');
        self::assertSame('youtube', $yt['provider']);
        self::assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1&rel=0', $yt['embedUrl']);
        self::assertSame('youtube', $parse('https://youtu.be/dQw4w9WgXcQ')['provider']);
        self::assertSame('youtube', $parse('https://youtube.com/shorts/dQw4w9WgXcQ')['provider']);

        $vimeo = $parse('https://vimeo.com/76979871');
        self::assertSame('https://player.vimeo.com/video/76979871?autoplay=1&dnt=1', $vimeo['embedUrl']);

        $file = $parse('/uploads/videos/intro.mp4');
        self::assertSame('file', $file['provider']);
        self::assertSame('video/mp4', $file['fileType']);

        self::assertNull($parse('javascript:alert(1)')['provider']);
        self::assertNull($parse('https://evil.example/?x=youtube.com/watch?v=dQw4w9WgXcQ')['provider']);
        self::assertNull($parse('https://example.com/page.html')['provider']);
        self::assertFalse($video->shouldRender($this->ctx('core.video', []), ['provider' => null]));
    }

    public function testCountdownExpiresAndHidesOnlyWhenConfigured(): void
    {
        $block = new CountdownBlock();
        $future = (new \DateTimeImmutable('+2 days +3 hours'))->format('Y-m-d\TH:i');
        $past = (new \DateTimeImmutable('-1 hour'))->format('Y-m-d\TH:i');

        $running = $block->resolve($this->ctx('core.countdown', ['endsAt' => $future]));
        self::assertFalse($running['isExpired']);
        self::assertGreaterThanOrEqual(2, $running['parts']['d']);
        self::assertTrue($block->shouldRender($this->ctx('core.countdown', []), $running));

        $expiredHidden = $block->resolve($this->ctx('core.countdown', ['endsAt' => $past, 'hideWhenExpired' => true]));
        self::assertTrue($expiredHidden['isExpired']);
        self::assertFalse($block->shouldRender($this->ctx('core.countdown', []), $expiredHidden));

        $expiredShown = $block->resolve($this->ctx('core.countdown', ['endsAt' => $past, 'hideWhenExpired' => false]));
        self::assertTrue($block->shouldRender($this->ctx('core.countdown', []), $expiredShown));

        $invalid = $block->resolve($this->ctx('core.countdown', ['endsAt' => 'not-a-date']));
        self::assertNull($invalid['endsAtIso']);
        self::assertFalse($block->shouldRender($this->ctx('core.countdown', []), $invalid));
    }

    public function testImageBannerSanitizesLinkAndSkipsUnsafeImages(): void
    {
        $block = new ImageBannerBlock(imageUrlResolver: new PassThroughImageResolver());

        $unsafe = $block->resolve($this->ctx('core.image_banner', ['desktopImage' => '//evil.example/x.jpg', 'url' => 'javascript:alert(1)']));
        self::assertSame('', $unsafe['url']);
        self::assertNull($unsafe['desktopUrl']);
        self::assertFalse($block->shouldRender($this->ctx('core.image_banner', []), $unsafe));

        $ok = $block->resolve($this->ctx('core.image_banner', ['desktopImage' => '/images/banner.jpg', 'url' => '/sale']));
        self::assertSame('/images/banner.jpg', $ok['desktopUrl']);
        self::assertTrue($block->shouldRender($this->ctx('core.image_banner', []), $ok));
    }

    public function testEntityPickerRegistrySanitizesIdsAndProviderOutput(): void
    {
        self::assertSame(['3', '7', '12'], EntityPickerRegistry::sanitizeIds(' 3, 7,12,7, <script>, ../x'));
        self::assertSame(['5'], EntityPickerRegistry::sanitizeIds(5));
        self::assertSame([], EntityPickerRegistry::sanitizeIds(null));

        $registry = new EntityPickerRegistry([$this->spyProvider()]);
        self::assertTrue($registry->has('category'));
        self::assertFalse($registry->has('unknown'));
        self::assertSame([], $registry->search('category', '   '));

        $results = $registry->search('category', 'pen');
        self::assertSame(['1', '2'], array_column($results, 'id'), 'Invalid IDs from providers must be dropped.');
        self::assertSame(['1' => 'Pens'], $registry->getLabels('category', ['1', '404']));
    }

    public function testEntityPickerComponentSelectsRemovesAndEmitsSanitizedValue(): void
    {
        $responder = new LiveResponder();
        $picker = new EntityPickerComponent(new EntityPickerRegistry([$this->spyProvider()]));
        $picker->setLiveResponder($responder);
        $picker->refType = 'category';
        $picker->blockId = 'b1';
        $picker->field = 'categoryIds';
        $picker->multiple = true;
        $picker->value = '1';

        $picker->query = 'pen';
        self::assertSame(['2'], array_column($picker->getResults(), 'id'), 'Already selected items are hidden from results.');

        $picker->select('2');
        self::assertSame('1,2', $picker->value);
        self::assertSame('', $picker->query);
        self::assertSame([
            ['id' => '1', 'label' => 'Pens', 'missing' => false],
            ['id' => '2', 'label' => '2', 'missing' => true],
        ], $picker->getSelectedItems());

        $picker->select('bad id!');
        self::assertSame('1,2', $picker->value);

        $picker->remove('1');
        self::assertSame('2', $picker->value);

        $events = $responder->getEventsToEmit();
        self::assertCount(2, $events);
        self::assertSame(EntityPickerComponent::EVENT_CHANGE, $events[1]['event']);
        self::assertSame(['blockId' => 'b1', 'field' => 'categoryIds', 'value' => '2'], $events[1]['data']);

        $single = new EntityPickerComponent(new EntityPickerRegistry([$this->spyProvider()]));
        $single->setLiveResponder(new LiveResponder());
        $single->value = '1';
        $single->select('2');
        self::assertSame('2', $single->value, 'Single mode replaces the selection.');
    }

    public function testPageEditorAppliesPickerChangeAsSanitizedFieldUpdate(): void
    {
        $pickerBlock = new class extends \LiveUX\PageBuilderBundle\Block\AbstractPageBlock {
            public function getSchema(): \LiveUX\PageBuilderBundle\Schema\BlockSchema
            {
                return \LiveUX\PageBuilderBundle\Schema\BlockSchema::create()
                    ->addEntityPicker('categoryIds', 'Categories', 'category', true);
            }
        };
        $locator = new class($pickerBlock) implements ContainerInterface {
            public function __construct(private readonly object $block)
            {
            }

            public function get(string $id): mixed
            {
                return $this->block;
            }

            public function has(string $id): bool
            {
                return $id === 'test.picker';
            }
        };
        $registry = new BlockRegistry($locator, ['test.picker' => ['type' => 'test.picker', 'label' => 'Picker']]);
        $manager = new PageManager(new InMemoryStorage(), $this->dispatcher());
        $manager->saveDraft(new PageKey('home'), [new BlockInstance('b1', 'test.picker')]);

        $resolver = new class implements TemplateResolverInterface {
            public function resolveBlockTemplate(string $blockType, BlockContext $context): string
            {
                return 'b.html.twig';
            }
        };
        $renderer = new PageRenderer($registry, $resolver, new Environment(new ArrayLoader(['b.html.twig' => ''])));
        $pickers = new EntityPickerRegistry([$this->spyProvider()]);

        $editor = new PageEditorComponent($manager, $registry, $renderer, new PageAuditor([]), entityPickers: $pickers);
        $editor->mount('home');

        self::assertTrue($editor->isPickerAvailable('category'));
        self::assertFalse($editor->isPickerAvailable('product'));
        self::assertSame('3,7', $editor->pickerValue(['3', ' 7', '<x>']));

        $editor->onPickerChange('b1', 'categoryIds', '3, 7,<script>');
        self::assertSame('3,7', $editor->getBlockInstances()[0]->data['categoryIds']);
        self::assertTrue($editor->hasUnsavedChanges);
        self::assertSame(0, $editor->stateRevision);

        $editor->updateField('b1', 'undeclaredField', 'injected', 'text');
        self::assertArrayNotHasKey('undeclaredField', $editor->getBlockInstances()[0]->data);
        self::assertSame(0, $editor->stateRevision);

        $editor->undo();
        self::assertSame(1, $editor->stateRevision);
    }

    public function testCacheInvalidatorInvalidatesOnlyValidTagsOnTagAwarePools(): void
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $pool->get('frag', static function (ItemInterface $item): string {
            $item->tag(['pb_block', 'pb_products']);

            return 'html';
        });
        self::assertTrue($pool->hasItem('frag'));

        $invalidator = new PageBuilderCacheInvalidator($pool);
        self::assertTrue($invalidator->supportsTags());
        self::assertFalse($invalidator->invalidateTags(['bad tag!', '']));
        self::assertTrue($pool->hasItem('frag'));
        self::assertTrue($invalidator->invalidateTags(['pb_products']));
        self::assertFalse($pool->hasItem('frag'));

        $noTags = new PageBuilderCacheInvalidator(new ArrayAdapter());
        self::assertFalse($noTags->supportsTags());
        self::assertFalse($noTags->invalidateAllBlocks());
    }

    public function testDoctorFailsWhenABlockSchemaCannotBeBuilt(): void
    {
        $broken = new class extends AbstractPageBlock {
            public function getSchema(): BlockSchema
            {
                throw new RuntimeException('Call to undefined method addFoo()');
            }
        };
        $locator = new class($broken) implements ContainerInterface {
            public function __construct(private readonly object $block)
            {
            }

            public function get(string $id): mixed
            {
                return $this->block;
            }

            public function has(string $id): bool
            {
                return $id === 'app.broken';
            }
        };
        $emptyLocator = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new RuntimeException('none');
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
        $resolver = new class implements TemplateResolverInterface {
            public function resolveBlockTemplate(string $blockType, BlockContext $context): string
            {
                return 'x';
            }
        };

        $command = new DoctorCommand(
            new InMemoryStorage(),
            new BlockRegistry($locator, ['app.broken' => ['type' => 'app.broken', 'label' => 'Broken']]),
            new HierarchyProviderRegistry($emptyLocator, []),
            $resolver,
            new PassThroughImageResolver(),
        );
        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('app.broken', $tester->getDisplay());
        self::assertStringContainsString('addFoo', $tester->getDisplay());
    }

    public function testLocalDateTimeParserInterpretsEditorInputInConfiguredTimezone(): void
    {
        $istanbul = new LocalDateTimeParser('Europe/Istanbul');
        $parsed = $istanbul->parse('2026-12-31T23:59');
        self::assertInstanceOf(\DateTimeImmutable::class, $parsed);
        self::assertSame('2026-12-31T20:59:00+00:00', $parsed->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));

        self::assertSame('23:59:59', $istanbul->parse('2026-12-31', true)->format('H:i:s'));
        self::assertFalse($istanbul->parse('not-a-date'));
        self::assertNull($istanbul->parse('  '));
        self::assertSame('2026-01-01T00:00:00+00:00', $istanbul->parse('2026-01-01T00:00:00Z')->format(DATE_ATOM), 'Explicit offsets must win.');

        self::assertSame(date_default_timezone_get(), (new LocalDateTimeParser('Not/AZone'))->getTimezone()->getName());
    }

    public function testScheduleRuleNoLongerShiftsEditorTimesByServerTimezone(): void
    {
        // Editor in Istanbul (UTC+3) schedules a block to start one hour ago, local time.
        $startedLocal = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))->modify('-1 hour')->format('Y-m-d\TH:i');
        $ctx = new BlockContext(new BlockInstance('s1', 'core.cta', schedule: ['startAt' => $startedLocal]), new PageKey('home'));

        self::assertTrue((new ScheduleVisibilityRule(new LocalDateTimeParser('Europe/Istanbul')))->isVisible($ctx));
        self::assertFalse(
            (new ScheduleVisibilityRule(new LocalDateTimeParser('UTC')))->isVisible($ctx),
            'Interpreting the same local input as UTC pushes the start 2 hours into the future (the old bug).',
        );
    }

    public function testCacheVaryingBlocksStoreOneFragmentPerVariant(): void
    {
        $block = new class extends AbstractPageBlock implements CacheVaryingBlockInterface {
            public string $variant = 'guest';
            public int $resolveCount = 0;

            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function resolve(BlockContext $context): array
            {
                ++$this->resolveCount;

                return ['label' => 'price-for-' . $this->variant];
            }

            public function isCacheable(BlockContext $context): bool
            {
                return true;
            }

            public function getCacheTtl(BlockContext $context): ?int
            {
                return 60;
            }

            public function getCacheTags(BlockContext $context): array
            {
                return ['pb_block'];
            }

            public function getCacheVaryKey(BlockContext $context): string
            {
                return 'grp:' . $this->variant;
            }
        };
        $locator = new class($block) implements ContainerInterface {
            public function __construct(private readonly object $block)
            {
            }

            public function get(string $id): mixed
            {
                return $this->block;
            }

            public function has(string $id): bool
            {
                return $id === 'test.vary';
            }
        };
        $resolver = new class implements TemplateResolverInterface {
            public function resolveBlockTemplate(string $blockType, BlockContext $context): string
            {
                return 'v.html.twig';
            }
        };
        $renderer = new PageRenderer(
            new BlockRegistry($locator, ['test.vary' => ['type' => 'test.vary', 'label' => 'Vary']]),
            $resolver,
            new Environment(new ArrayLoader(['v.html.twig' => '{{ data.label }}'])),
            [],
            null,
            2,
            new TagAwareAdapter(new ArrayAdapter()),
        );
        $instance = new BlockInstance('v1', 'test.vary');
        $key = new PageKey('home');

        self::assertSame('price-for-guest', $renderer->renderSingleBlock($key, $instance));
        self::assertSame('price-for-guest', $renderer->renderSingleBlock($key, $instance));
        self::assertSame(1, $block->resolveCount);

        $block->variant = 'dealers';
        self::assertSame('price-for-dealers', $renderer->renderSingleBlock($key, $instance), 'A different audience must never receive another audience\'s cached HTML.');
        self::assertSame(2, $block->resolveCount);

        $block->variant = 'guest';
        self::assertSame('price-for-guest', $renderer->renderSingleBlock($key, $instance));
        self::assertSame(2, $block->resolveCount, 'Each variant keeps its own cached fragment.');
    }

    public function testFaqStructuredDataIsEmittedOncePerPage(): void
    {
        $faq = new FaqBlock();
        $items = ['items' => [['question' => 'Q?', 'answer' => 'A.']]];

        self::assertNotNull($faq->resolve($this->ctx('core.faq', $items))['jsonLd']);
        self::assertNull($faq->resolve($this->ctx('core.faq', $items))['jsonLd'], 'Second FAQ block on the same page must not duplicate FAQPage.');

        $faq->reset();
        self::assertNotNull($faq->resolve($this->ctx('core.faq', $items))['jsonLd'], 'Next request starts fresh.');

        $editorCtx = new BlockContext(new BlockInstance('e1', 'core.faq', data: $items), new PageKey('home'), isEditor: true);
        $faq->reset();
        self::assertNull($faq->resolve($editorCtx)['jsonLd'], 'Editor canvas never outputs structured data.');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function ctx(string $type, array $data): BlockContext
    {
        return new BlockContext(new BlockInstance('x1', $type, data: $data), new PageKey('home'));
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
    }

    private function spyProvider(): EntityPickerProviderInterface
    {
        return new class implements EntityPickerProviderInterface {
            public function getRefType(): string
            {
                return 'category';
            }

            public function search(string $query, int $limit = 10): array
            {
                return [
                    ['id' => 1, 'label' => 'Pens', 'hint' => 'Top level'],
                    ['id' => '2', 'label' => 'Pen Sets'],
                    ['id' => '../etc', 'label' => 'Evil'],
                    ['label' => 'No id'],
                ];
            }

            public function getLabels(array $ids): array
            {
                return array_intersect_key(['1' => 'Pens'], array_flip($ids));
            }
        };
    }
}
