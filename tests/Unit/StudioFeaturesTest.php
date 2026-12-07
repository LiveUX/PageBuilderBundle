<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use DateTimeImmutable;
use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\RichTextBlock;
use LiveUX\PageBuilderBundle\Command\PublishScheduledCommand;
use LiveUX\PageBuilderBundle\Diff\BlockTreeDiffer;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Preview\PatternPreviewUrlResolver;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Preview\PreviewResponseListener;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Service\UiTranslator;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class StudioFeaturesTest extends TestCase
{
    public function testUiTranslatorTranslatesBlocksAndGroupsWithFallback(): void
    {
        $translator = new class implements TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                $map = [
                    'page_builder.blocks.core_cta' => 'Harekete Geçirici Bant',
                    'page_builder.groups.hero_banners' => 'Hero ve Bannerlar',
                ];

                return $map[$id] ?? $id;
            }

            public function getLocale(): string
            {
                return 'tr';
            }
        };

        $ui = new UiTranslator($translator);
        self::assertSame('Harekete Geçirici Bant', $ui->blockLabel('core.cta', 'Call to Action Strip'));
        self::assertSame('Custom Block', $ui->blockLabel('app.custom_block', 'Custom Block'));
        self::assertSame('Hero ve Bannerlar', $ui->groupLabel('Hero & Banners'));
        self::assertSame('Other Group', $ui->groupLabel('Other Group'));
    }

    public function testPatternPreviewUrlResolverAndPreviewResponseListener(): void
    {
        $resolver = new PatternPreviewUrlResolver([
            'home' => '/',
            '*' => '/page/{code}?lang={locale}',
        ]);

        self::assertSame('/', $resolver->resolvePageUrl(new PageKey('home')));
        self::assertSame('/page/summer_sale?lang=tr', $resolver->resolvePageUrl(new PageKey('summer_sale', 'tr')));

        $tokens = new PreviewTokenService('test-secret-key');
        $key = new PageKey('home');
        $validToken = $tokens->generateToken($key, 600);

        $stack = new RequestStack();
        $request = Request::create('/?pb_preview=' . urlencode($validToken));
        $stack->push($request);

        $previewContext = new PreviewContext($stack, $tokens);
        self::assertTrue($previewContext->isPreview($key));
        self::assertFalse($previewContext->isPreview(new PageKey('other')));

        $kernel = $this->createStub(HttpKernelInterface::class);
        $response = new Response('draft html');
        $listener = new PreviewResponseListener();
        $listener(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
    }

    public function testBlockTreeDifferDetectsAddedRemovedChangedAndMoved(): void
    {
        $differ = new BlockTreeDiffer();
        $old = [
            new BlockInstance('b1', 'core.cta', 1, true, ['title' => 'Old Title', 'buttonLabel' => 'Go']),
            new BlockInstance('b2', 'core.rich_text', 1, true, ['title' => 'Stay']),
            new BlockInstance('b3', 'core.cta', 1, true, ['title' => 'Removed']),
        ];
        $new = [
            new BlockInstance('b2', 'core.rich_text', 1, true, ['title' => 'Stay']),
            new BlockInstance('b1', 'core.cta', 1, false, ['buttonLabel' => 'Go', 'title' => 'New Title']),
            new BlockInstance('b4', 'core.cta', 1, true, ['title' => 'Brand New']),
        ];

        $diff = $differ->diff($old, $new);
        $byId = [];
        foreach ($diff as $entry) {
            $byId[$entry['id']] = $entry;
        }

        self::assertSame(BlockTreeDiffer::MOVED, $byId['b2']['status']);
        self::assertSame(BlockTreeDiffer::CHANGED, $byId['b1']['status']);
        self::assertContains('title', $byId['b1']['fields']);
        self::assertContains('@active', $byId['b1']['fields']);
        self::assertSame(BlockTreeDiffer::ADDED, $byId['b4']['status']);
        self::assertSame(BlockTreeDiffer::REMOVED, $byId['b3']['status']);
    }

    public function testEditorSeoSchedulePreviewCopySectionsAndDiff(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $registry = $this->createRegistry();
        $twig = $this->createTwig();
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $tokens = new PreviewTokenService('unit-secret');
        $urlResolver = new PatternPreviewUrlResolver(['home' => '/', '*' => '/page/{code}']);
        $parser = new LocalDateTimeParser('UTC');

        $editor = new PageEditorComponent(
            pageManager: $manager,
            blockRegistry: $registry,
            pageRenderer: $renderer,
            pageAuditor: new PageAuditor([]),
            previewTokens: $tokens,
            previewUrlResolver: $urlResolver,
            differ: new BlockTreeDiffer(),
            dateTimeParser: $parser,
            previewTtlSeconds: 1800,
        );
        $editor->mount('home');
        $editor->addBlock('core.cta');

        // 1. SEO meta marks dirty & persists
        $editor->updatePageMeta('title', 'Spring Campaign');
        $editor->updatePageMeta('description', 'Save 25% all week.');
        $editor->updatePageMeta('noindex', '1');
        self::assertTrue($editor->hasUnsavedChanges);
        $editor->publish('Initial release');
        self::assertFalse($editor->hasUnsavedChanges);
        self::assertSame('Spring Campaign', $manager->load(new PageKey('home'))?->publishedMeta['title']);

        // 2. Preview link generation + Twig auto-preview & SEO head rendering
        $editor->updateField($editor->getBlockInstances()[0]->id, 'title', 'Draft Headline');
        $editor->saveDraft();
        self::assertTrue($editor->isPreviewAvailable());
        $editor->generatePreviewLink();
        self::assertNotNull($editor->previewUrl);
        self::assertStringContainsString('?pb_preview=', $editor->previewUrl);

        parse_str((string) parse_url($editor->previewUrl, PHP_URL_QUERY), $qs);
        $stack = new RequestStack();
        $stack->push(Request::create('/?pb_preview=' . urlencode((string) ($qs['pb_preview'] ?? ''))));
        $ext = new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver(), new UiTranslator(), new PreviewContext($stack, $tokens), $stack);
        self::assertTrue($ext->isPreview('home'));
        self::assertStringContainsString('Draft Headline', $ext->renderPage('home'));
        self::assertStringContainsString('noindex, nofollow', $ext->renderHead('home'));
        self::assertStringContainsString('Save 25% all week.', $ext->renderHead('home'));

        // 3. Revision diff compares v1 published vs current draft
        $revs = $editor->getRevisions();
        self::assertCount(1, $revs);
        $editor->compareRevision($revs[0]->id);
        $diff = $editor->getRevisionDiff();
        self::assertNotNull($diff);
        self::assertCount(1, $diff['entries']);
        self::assertSame(BlockTreeDiffer::CHANGED, $diff['entries'][0]['status']);
        self::assertSame(['title'], $diff['entries'][0]['fields']);

        // 4. Scheduled publish rejects past date and accepts future date
        $editor->schedulePublish('2020-01-01T10:00');
        self::assertNotNull($editor->errorMessage);
        $future = (new DateTimeImmutable('+2 hours', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i');
        $editor->schedulePublish($future);
        self::assertNull($editor->errorMessage);
        self::assertSame($future, $editor->scheduledAt);
        $editor->cancelSchedule();
        self::assertNull($editor->scheduledAt);

        // 5. Copy page to another code
        $editor->copyPage('spring_clone', 'en', 'default');
        self::assertNull($editor->errorMessage);
        $cloned = $manager->load(new PageKey('spring_clone', 'en', 'default'));
        self::assertNotNull($cloned);
        self::assertSame('Spring Campaign', $cloned->draftMeta['title']);

        // 6. Save, insert, and delete reusable section
        $blockId = $editor->getBlockInstances()[0]->id;
        $editor->saveBlockAsSection($blockId, 'Promo Banner');
        $sections = $editor->getSavedSections();
        self::assertCount(1, $sections);
        self::assertSame('Promo Banner', $sections[0]->note);

        $beforeCount = count($editor->getBlockInstances());
        $editor->insertSection($sections[0]->id);
        self::assertCount($beforeCount + 1, $editor->getBlockInstances());
        self::assertNotSame($blockId, $editor->getBlockInstances()[$beforeCount]->id);

        $editor->deleteSection($sections[0]->id);
        self::assertSame([], $editor->getSavedSections());
    }

    public function testPublishScheduledCommandPromotesDuePages(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $key = new PageKey('promo');
        $manager->schedulePublish(
            $key,
            new DateTimeImmutable('-5 minutes'),
            [new BlockInstance('blk_1', 'core.cta', 1, true, ['title' => 'Scheduled Live'])],
            ['title' => 'Scheduled SEO'],
            'admin',
        );

        $tester = new CommandTester(new PublishScheduledCommand($manager));
        $exitCode = $tester->execute([]);
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('promo::default::default::default', $tester->getDisplay());

        $doc = $manager->load($key);
        self::assertNotNull($doc);
        self::assertNull($doc->schedule);
        self::assertSame('Scheduled SEO', $doc->publishedMeta['title']);
        self::assertCount(1, $manager->listRevisions($key));
    }

    private function createRegistry(): BlockRegistry
    {
        $cta = new CtaBlock(new LinkValidator());
        $rich = new RichTextBlock(new ContentSanitizer());

        return new BlockRegistry(
            new ServiceLocator([
                'core.cta' => static fn (): CtaBlock => $cta,
                'core.rich_text' => static fn (): RichTextBlock => $rich,
            ]),
            [
                'core.cta' => ['type' => 'core.cta', 'label' => 'Call to Action Strip', 'group' => 'Conversion'],
                'core.rich_text' => ['type' => 'core.rich_text', 'label' => 'Rich Text / SEO Block', 'group' => 'Content'],
            ],
        );
    }

    private function createTwig(): Environment
    {
        $loader = new FilesystemLoader();
        $loader->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');

        return new Environment($loader);
    }
}
