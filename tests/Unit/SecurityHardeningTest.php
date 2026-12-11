<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule;
use LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule;
use LiveUX\PageBuilderBundle\Block\Core\AnnouncementBlock;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Block\Core\ImageBannerBlock;
use LiveUX\PageBuilderBundle\Block\Core\RawHtmlBlock;
use LiveUX\PageBuilderBundle\Block\Core\VideoBlock;
use LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Experiment\AbCookieResponseListener;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageMeta;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Preview\PreviewResponseListener;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Renderer\ScheduleVisibilityRule;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\ReferenceExtractor;
use LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class SecurityHardeningTest extends TestCase
{
    public function testRawHtmlPrivilegeEscalationBlockedAcrossAllEditorActions(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $rawBlock = new RawHtmlBlock(new ContentSanitizer(), true);
        $registry = new BlockRegistry(
            new ServiceLocator(['core.raw_html' => static fn (): RawHtmlBlock => $rawBlock]),
            ['core.raw_html' => ['type' => 'core.raw_html', 'label' => 'Raw HTML', 'group' => 'Content']],
        );

        // Seed a page authored by a Super Admin with mode=raw
        $home = new PageKey('home');
        $seed = [new BlockInstance('raw1', 'core.raw_html', 1, true, ['mode' => 'raw', 'code' => '<div id="trusted">ok</div>'])];
        $manager->publish($home, 'superadmin', 'seed', $seed);

        // Regular editor has VIEW / EDIT_DRAFT / ROLLBACK but NOT RAW_HTML
        $regularAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $regularAuth->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => $attribute !== PageBuilderPermissions::RAW_HTML,
        );

        $twig = new Environment(new FilesystemLoader([dirname(__DIR__, 2) . '/templates']));
        $editor = new PageEditorComponent(
            pageManager: $manager,
            blockRegistry: $registry,
            pageRenderer: new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig),
            pageAuditor: new PageAuditor([]),
            authChecker: $regularAuth,
            allowRawHtml: true,
        );
        $editor->mount('home');

        // 1. Editing code of an existing mode=raw block must throw AccessDeniedException
        try {
            $editor->updateField('raw1', 'code', '<script>alert(1)</script>', 'code');
            self::fail('Expected AccessDeniedException when regular editor modifies existing raw_html block.');
        } catch (AccessDeniedException) {
            self::addToAssertionCount(1);
        }

        // 2. Duplicating mode=raw block must downgrade the copy to sanitized
        $editor->duplicateBlock('raw1');
        $blocks = $editor->getBlockInstances();
        self::assertCount(2, $blocks);
        self::assertSame('sanitized', $blocks[1]->data['mode']);

        // 3. Copying page without RAW_HTML downgrades copied page's raw_html block to sanitized
        $editor->copyPage('copied_page');
        $copied = $manager->load(new PageKey('copied_page'));
        self::assertNotNull($copied);
        self::assertSame('sanitized', $copied->draftBlocks[0]->data['mode']);

        // 4. Restoring a revision with mode=raw without RAW_HTML downgrades restored draft BOTH in memory AND in storage
        $revs = $editor->getRevisions();
        $editor->restoreRevision($revs[0]->id);
        self::assertSame('sanitized', $editor->getBlockInstances()[0]->data['mode']);
        self::assertSame('sanitized', $manager->load($home)?->draftBlocks[0]->data['mode'], 'Storage must never retain mode=raw after unprivileged restoreRevision.');

        // 5. Internal underscore-prefixed field names are rejected
        $editor->updateField('raw1', '_active_slots', 'a', 'text');
        self::assertArrayNotHasKey('_active_slots', $editor->getBlockInstances()[0]->data);

        // 6. Saving a mode=raw block as a reusable section without RAW_HTML downgrades it to sanitized
        $manager->saveDraft($home, $seed);
        $editor->mount('home');
        $editor->saveBlockAsSection('raw1', 'Shared Embed');
        $sections = $editor->getSavedSections();
        self::assertCount(1, $sections);
        self::assertSame('sanitized', $sections[0]->data['mode']);
    }

    public function testVideoRejectsMailtoSchemeAndHierarchyGuardsCoverEdit(): void
    {
        $video = new VideoBlock();
        $ctx = new BlockContext(new BlockInstance('v1', 'core.video', 1, true, ['url' => 'mailto:user@test.mp4']), new PageKey('home'), false, false, 0, 0);
        $resolved = $video->resolve($ctx);
        self::assertNull($resolved['provider']);
        self::assertNull($resolved['fileUrl']);

        $called = false;
        $provider = new class ($called) implements HierarchyProviderInterface {
            public function __construct(private bool &$called) {}
            public function getNodes(?string $parentId): array { return []; }
            public function getBreadcrumbs(?string $nodeId): array { return []; }
            public function reorder(?string $parentId, array $orderedIds): void {}
            public function toggleVisibility(string $nodeId, bool $visible): void {}
            public function updateCoverImage(string $nodeId, ?string $imagePath): void { $this->called = true; }
            public function moveNode(string $nodeId, ?string $newParentId, int $position): void {}
            public function getCardTemplate(): ?string { return null; }
        };

        $reg = new HierarchyProviderRegistry(
            new ServiceLocator(['no_cover' => static fn () => $provider]),
            ['no_cover' => ['alias' => 'no_cover', 'label' => 'No Cover', 'supportsReparenting' => false, 'supportsCoverEdit' => false]],
        );
        $sorter = new HierarchySorterComponent($reg, new EventDispatcher());
        $sorter->provider = 'no_cover';
        $sorter->updateCoverImage('1', '/images/test.jpg');
        self::assertFalse($called, 'updateCoverImage must be ignored when supportsCoverEdit is false.');
    }

    public function testPublicFormRedirectRejectsOpenRedirects(): void
    {
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $controller = new PublicInteractionController($manager, new EventDispatcher());

        foreach ([
            'https://example.com//evil.com',
            'https://example.com/\evil.com',
            '//evil.com/phish',
            '/\evil.com',
            "https://example.com/ok\r\nLocation: https://evil.com",
            'https://evil.com/steal',
        ] as $badReferer) {
            $req = Request::create('https://example.com/_liveux-pb/form/submit', 'POST', [
                '_pb_page' => 'missing',
                '_pb_block' => 'none',
            ]);
            $req->headers->set('Referer', $badReferer);
            $res = $controller->submitForm($req);
            self::assertInstanceOf(RedirectResponse::class, $res);
            self::assertSame('/', $res->getTargetUrl(), 'Failed to block open redirect for: ' . $badReferer);
        }
    }

    public function testPageMetaSanitizesOgImageAndExtractorProtectsIt(): void
    {
        self::assertArrayNotHasKey('ogImage', PageMeta::normalize(['ogImage' => 'javascript:alert(1)']));
        self::assertArrayNotHasKey('ogImage', PageMeta::normalize(['ogImage' => 'data:image/svg+xml,<svg/>']));
        self::assertArrayNotHasKey('ogImage', PageMeta::normalize(['ogImage' => '//evil.com/x.png']));
        self::assertArrayNotHasKey('ogImage', PageMeta::normalize(['ogImage' => '../secret.png']));
        self::assertSame('/images/og.jpg', PageMeta::normalize(['ogImage' => '/images/og.jpg'])['ogImage']);
        self::assertSame('https://cdn.example.com/og.jpg', PageMeta::normalize(['ogImage' => 'https://cdn.example.com/og.jpg'])['ogImage']);

        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $doc = $manager->saveDraft(new PageKey('home'), [], null, null, ['ogImage' => '/uploads/og-banner.jpg']);

        $extractor = new ReferenceExtractor(new BlockRegistry(new ServiceLocator([]), []));
        $usages = $extractor->extractDocument($doc);
        self::assertCount(1, $usages);
        self::assertSame('media', $usages[0]->refType);
        self::assertSame('uploads/og-banner.jpg', $usages[0]->refId);
    }

    public function testScheduleAuditBulkFixOnlyTouchesViolatingBlocks(): void
    {
        $rule = new ScheduleAndVisibilityAuditRule(new LocalDateTimeParser('UTC'));
        $healthy = new BlockInstance('ok1', 'core.cta', 1, true, ['title' => 'Active'], schedule: ['startAt' => '2025-01-01', 'endAt' => '2099-01-01']);
        $expired = new BlockInstance('exp1', 'core.cta', 1, true, ['title' => 'Expired'], schedule: ['startAt' => '2020-01-01', 'endAt' => '2021-01-01']);

        $fixed = $rule->fix(new PageKey('home'), [$healthy, $expired], ScheduleAndVisibilityAuditRule::CODE_SCHEDULE_EXPIRED, null);
        self::assertTrue($fixed[0]->active, 'Healthy block must stay active during bulk expired fix.');
        self::assertFalse($fixed[1]->active, 'Expired block must be deactivated.');
    }

    public function testContentSanitizerPreservesHtmlAfterUnmatchedClosingDiv(): void
    {
        $sanitizer = new ContentSanitizer();
        $out = $sanitizer->sanitizeRichHtml('<p>Before</p></div><p>After</p><script>alert(1)</script>');
        self::assertStringContainsString('Before', $out);
        self::assertStringContainsString('After', $out);
        self::assertStringNotContainsString('script', $out);
    }

    public function testPreviewContextMarksMainRequestDuringSubRequest(): void
    {
        $tokens = new PreviewTokenService('subreq-secret');
        $key = new PageKey('home');
        $tok = $tokens->generateToken($key, 300);

        $stack = new RequestStack();
        $main = Request::create('/?pb_preview=' . urlencode($tok));
        $sub = Request::create('/_fragment');
        $stack->push($main);
        $stack->push($sub);

        $ctx = new PreviewContext($stack, $tokens);
        self::assertTrue($ctx->isPreview($key));
        self::assertTrue($main->attributes->get(PreviewContext::REQUEST_ATTRIBUTE));
    }

    public function testAbCookieIsHttpOnlyAndFormNormalizeHandlesMissingRequired(): void
    {
        $stack = new RequestStack();
        $req = Request::create('/');
        $stack->push($req);

        $assigner = new VariantAssigner($stack);
        $assigner->assign('btn_color', 100);
        $response = new Response('ok');
        (new AbCookieResponseListener($assigner))(new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $req,
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertTrue($cookies[0]->isHttpOnly());

        $fields = FormBlock::normalizeFields([['name' => 'phone', 'label' => 'Phone', 'type' => 'tel']]);
        self::assertCount(1, $fields);
        self::assertFalse($fields[0]['required']);
    }

    public function testSchemaTypeConfusionRepeaterInjectionAndDuplicateIdsAreBlocked(): void
    {
        $cta = new CtaBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.cta' => static fn (): CtaBlock => $cta]),
            ['core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Marketing']],
        );
        $loader = new FilesystemLoader([dirname(__DIR__, 2) . '/templates']);
        $loader->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');
        $twig = new Environment($loader);
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());

        $editor = new PageEditorComponent($manager, $registry, $renderer, new PageAuditor([]));
        $editor->mount('landing');
        $editor->addBlock('core.cta');
        $id = $editor->getBlockInstances()[0]->id;

        // Calling addRepeaterItem on a scalar text field or undeclared field must be ignored
        $editor->addRepeaterItem($id, 'title');
        $editor->addRepeaterItem($id, 'undeclaredRepeater');
        self::assertIsString($editor->getBlockInstances()[0]->data['title']);
        self::assertArrayNotHasKey('undeclaredRepeater', $editor->getBlockInstances()[0]->data);

        // Updating a field with invalid/repeater type must be rejected
        $editor->updateField($id, 'undeclaredSecret', 'boom', 'repeater');
        self::assertArrayNotHasKey('undeclaredSecret', $editor->getBlockInstances()[0]->data);

        // Importing JSON with array-in-scalar and duplicate IDs must coerce types and deduplicate IDs
        $editor->importJson(json_encode([
            'blocks' => [
                ['id' => 'dup_1', 'type' => 'core.cta', 'data' => ['title' => ['nested_array'], 'buttonLabel' => 'Go', 'buttonUrl' => '/go']],
                ['id' => 'dup_1', 'type' => 'core.cta', 'data' => ['title' => 'Second', 'buttonLabel' => 'Go', 'buttonUrl' => '/go']],
            ],
        ], JSON_THROW_ON_ERROR));

        $imported = $editor->getBlockInstances();
        self::assertCount(2, $imported);
        self::assertNotSame($imported[0]->id, $imported[1]->id, 'Duplicate block IDs must be regenerated.');
        self::assertIsString($imported[0]->data['title'], 'Array-in-scalar must be coerced to string default.');
        self::assertNotEmpty($renderer->renderBlocks(new PageKey('landing'), $imported));
    }

    public function testContentSanitizerEnforcesAllowlistEvenWithSymfonyHtmlSanitizer(): void
    {
        $symfonySanitizer = new HtmlSanitizer((new HtmlSanitizerConfig())->allowSafeElements());
        $sanitizer = new ContentSanitizer($symfonySanitizer);

        $html = '<h1>Big</h1><img src="https://evil.example/x.png"><a href="https://example.com" target="_blank">Link</a><a href="javascript:alert(1)">Bad</a>';
        $clean = $sanitizer->sanitizeRichHtml($html);

        self::assertStringNotContainsString('<h1', $clean);
        self::assertStringNotContainsString('<img', $clean);
        self::assertStringContainsString('rel="noopener noreferrer"', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
    }

    public function testAudienceVisibilityExpiredFormGuardOptimisticNewPageLockAndExtensionNormalization(): void
    {
        $stack = new RequestStack();
        $req = Request::create('/?utm_campaign=launch2026');
        $stack->push($req);

        $vipAuth = $this->createStub(AuthorizationCheckerInterface::class);
        $vipAuth->method('isGranted')->willReturnCallback(static fn (mixed $role): bool => $role === 'ROLE_VIP');

        $rule = new AudienceVisibilityRule($vipAuth, $stack);
        $key = new PageKey('home');
        self::assertTrue($rule->isVisible(new BlockContext(new BlockInstance('b1', 'core.cta', visibility: ['role' => 'ROLE_VIP', 'utm' => 'launch2026']), $key, false, false, 0, 0)));
        self::assertFalse($rule->isVisible(new BlockContext(new BlockInstance('b2', 'core.cta', visibility: ['role' => 'ROLE_DEALER']), $key, false, false, 0, 0)));
        self::assertFalse($rule->isVisible(new BlockContext(new BlockInstance('b3', 'core.cta', visibility: ['utm' => 'other']), $key, false, false, 0, 0)));

        // Expired FormBlock must reject POST submissions
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $expiredForm = new BlockInstance('f_exp', 'core.form', 1, true, ['formName' => 'contact'], schedule: ['endAt' => '2020-01-01']);
        $manager->publish($key, 'admin', 'v1', [$expiredForm]);

        $controller = new PublicInteractionController(
            pageManager: $manager,
            eventDispatcher: new EventDispatcher(),
            visibilityRules: [new ScheduleVisibilityRule(new LocalDateTimeParser('UTC'))],
        );
        $postReq = Request::create('/_liveux/pb/form/submit', 'POST', ['_pb_page' => $key->toString(), '_pb_block' => 'f_exp']);
        $postReq->headers->set('Accept', 'application/json');
        self::assertSame(404, $controller->submitForm($postReq)->getStatusCode());

        // Optimistic locking on brand-new page (expectedVersion: 0)
        $newKey = new PageKey('brand_new');
        $manager->saveDraft($newKey, [], 0, 'editorA');
        try {
            $manager->saveDraft($newKey, [], 0, 'editorB');
            self::fail('Expected PageConflictException when second editor saves with expectedVersion=0.');
        } catch (PageConflictException) {
            self::addToAssertionCount(1);
        }
        $manager->delete($newKey);
        self::assertNull($manager->load($newKey));

        // Preview response sets Referrer-Policy: no-referrer
        $prevReq = Request::create('/');
        $prevReq->attributes->set(PreviewContext::REQUEST_ATTRIBUTE, true);
        $prevResp = new Response('preview');
        (new PreviewResponseListener())(new ResponseEvent($this->createStub(HttpKernelInterface::class), $prevReq, HttpKernelInterface::MAIN_REQUEST, $prevResp));
        self::assertSame('no-referrer', $prevResp->headers->get('Referrer-Policy'));

        // PageBuilderExtension normalizes zh_CN -> zh_cn and blocks __pb_sections
        $twig = new Environment(new FilesystemLoader([dirname(__DIR__, 2) . '/templates']));
        $registry = new BlockRegistry(new ServiceLocator([]), []);
        $ext = new PageBuilderExtension($manager, new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig), new PassThroughImageResolver());
        $manager->publish(new PageKey('about', 'zh_cn'), 'admin', 'v1', [new BlockInstance('x', 'unknown.test')]);
        self::assertTrue($ext->hasPublishedPage('about', 'zh_CN'));
        self::assertFalse($ext->hasPublishedPage('__pb_sections'));
    }

    public function testInputBagArrayParamsSchemeAuthorityQuirksRoleAllAndImportEnvelopeValidation(): void
    {
        // 1. Array query/cookie/POST parameters must never throw Symfony InputBag BadRequestException
        $stack = new RequestStack();
        $req = Request::create('/');
        $req->query->replace(['pb_preview' => ['arr'], 'utm_campaign' => ['arr']]);
        $req->cookies->replace(['pb_ab_hero' => ['arr']]);
        $stack->push($req);

        $previewCtx = new PreviewContext($stack, new PreviewTokenService('secret-123'));
        self::assertFalse($previewCtx->isPreview(new PageKey('home')));

        $assigner = new VariantAssigner($stack);
        self::assertContains($assigner->assign('hero', 50), ['a', 'b']);

        $rule = new AudienceVisibilityRule(null, $stack);
        self::assertFalse($rule->isVisible(new BlockContext(new BlockInstance('u1', 'core.cta', visibility: ['utm' => 'summer']), new PageKey('home'), false, false, 0, 0)));

        // 2. role="all" must be visible to everyone and must NOT mark response private
        $cleanReq = Request::create('/');
        $cleanStack = new RequestStack();
        $cleanStack->push($cleanReq);
        $allRule = new AudienceVisibilityRule(null, $cleanStack);
        self::assertTrue($allRule->isVisible(new BlockContext(new BlockInstance('a1', 'core.cta', visibility: ['role' => 'all']), new PageKey('home'), false, false, 0, 0)));
        self::assertFalse($cleanReq->attributes->has(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR));

        // 3. Scheme-without-authority URLs (http:evil.com, https:?x) must be rejected everywhere
        $linkValidator = new \LiveUX\PageBuilderBundle\Security\LinkValidator();
        self::assertFalse($linkValidator->isSafe('http:evil.com'));
        self::assertFalse($linkValidator->isSafe('https:?foo=1'));
        self::assertNull((new PassThroughImageResolver())->resolve('http:evil.com/a.jpg'));
        self::assertSame([], PageMeta::normalize(['ogImage' => 'https:evil.com/og.jpg']));

        // 4. importJson preserves draftMeta and rejects arbitrary non-page JSON objects without wiping canvas
        $cta = new CtaBlock();
        $registry = new BlockRegistry(
            new ServiceLocator(['core.cta' => static fn (): CtaBlock => $cta]),
            ['core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Marketing']],
        );
        $loader = new FilesystemLoader([dirname(__DIR__, 2) . '/templates']);
        $loader->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');
        $twig = new Environment($loader);
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $editor = new PageEditorComponent($manager, $registry, new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig), new PageAuditor([]));
        $editor->mount('home');
        $editor->addBlock('core.cta');

        $editor->importJson('{"hello":"world"}');
        self::assertNotNull($editor->errorMessage);
        self::assertCount(1, $editor->getBlockInstances(), 'Invalid JSON structure must not wipe existing blocks.');

        $editor->importJson(json_encode([
            'draftBlocks' => [['id' => 'c1', 'type' => 'core.cta', 'data' => ['title' => 'Exported']]],
            'draftMeta' => ['title' => 'Exported SEO Title'],
        ], JSON_THROW_ON_ERROR));
        self::assertSame('Exported SEO Title', $editor->getPageMeta()['title']);
    }

    public function testPass23ContentSanitizerSchemaBoundsRendererFirstVisualHeadGuardAuditAndPublicController(): void
    {
        // 1. ContentSanitizer removes XML processing instructions, NUL bytes, invalid UTF-8, and rejects oversized HTML
        $sanitizer = new ContentSanitizer();
        $piClean = $sanitizer->sanitizeRichHtml("<?php echo 1; ?><?xml version='1.0'?><p>Ok\0!</p>");
        self::assertStringNotContainsString('<?php', $piClean);
        self::assertStringNotContainsString('<?xml', $piClean);
        self::assertStringContainsString('<p>Ok!</p>', $piClean);

        $invalidUtf8Clean = $sanitizer->sanitizeRichHtml("<p>Bad\xFFByte</p>");
        self::assertTrue(mb_check_encoding($invalidUtf8Clean, 'UTF-8'));

        $oversized = str_repeat('<p>a</p>', 40000);
        self::assertLessThanOrEqual(262144, strlen($sanitizer->sanitizeRichHtml($oversized)));

        // 2. BlockSchema::sanitizeData() drops undeclared / internal keys like _active_slots and clamps number bounds
        $schema = \LiveUX\PageBuilderBundle\Schema\BlockSchema::create()
            ->addNumber('limit', 'Limit', 8, 2, 16)
            ->addText('title', 'Title');
        $cleaned = $schema->sanitizeData([
            '_active_slots' => ['b'],
            'undeclared' => 'evil',
            'limit' => 999,
            'title' => 'Hello',
        ]);
        self::assertArrayNotHasKey('_active_slots', $cleaned);
        self::assertArrayNotHasKey('undeclared', $cleaned);
        self::assertSame(16, $cleaned['limit']);

        // 3. PageRenderer marks 1st visual block (skipping inactive + core.announcement_bar) as is_first and Extension suppresses unpublished og:type
        $announcement = new AnnouncementBlock();
        $banner = new ImageBannerBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.announcement' => static fn (): AnnouncementBlock => $announcement,
                'core.image_banner' => static fn (): ImageBannerBlock => $banner,
            ]),
            [
                'core.announcement' => ['type' => 'core.announcement', 'label' => 'Announcement', 'group' => 'Hero'],
                'core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Hero'],
            ],
        );
        $loader = new FilesystemLoader([dirname(__DIR__, 2) . '/templates']);
        $loader->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');
        $twig = new Environment($loader);
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $ext = new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver());
        $twig->addExtension($ext);
        $pageKey = new PageKey('lcp_test');
        $html = $renderer->renderBlocks($pageKey, [
            new BlockInstance('ann1', 'core.announcement', 1, true, ['title' => 'Notice']),
            new BlockInstance('ban_hidden', 'core.image_banner', 1, false, ['desktopImage' => '/hidden.jpg', 'alt' => 'Hidden']),
            new BlockInstance('ban_lcp', 'core.image_banner', 1, true, ['desktopImage' => '/hero.jpg', 'alt' => 'Hero']),
        ]);
        self::assertStringContainsString('fetchpriority="high"', $html);

        self::assertSame('', $ext->renderHead('missing_page'));

        // 4. MediaAndCtaAuditRule detects missing alt, orphan CTA, and duplicate A/B keys
        $auditRule = new MediaAndCtaAuditRule();
        $issues = $auditRule->audit($pageKey, [
            new BlockInstance('ban1', 'core.image_banner', 1, true, ['desktopImage' => '/a.jpg', 'alt' => '', 'caption' => '']),
            new BlockInstance('cta1', 'core.cta', 1, true, ['title' => 'Buy', 'buttonLabel' => 'Go', 'buttonUrl' => '']),
            new BlockInstance('ab1', 'core.ab_test', 1, true, ['experimentKey' => 'hero_exp']),
            new BlockInstance('ab2', 'core.ab_test', 1, true, ['experimentKey' => 'hero_exp']),
        ]);
        $codes = array_map(static fn ($i): string => $i->code, $issues);
        self::assertContains(MediaAndCtaAuditRule::CODE_MISSING_ALT, $codes);
        self::assertContains(MediaAndCtaAuditRule::CODE_ORPHAN_CTA, $codes);
        self::assertContains(MediaAndCtaAuditRule::CODE_DUPLICATE_AB_KEY, $codes);

        // 5. PublicInteractionController sanitizes CRLF header injection, validates tracking href/page, and enforces rate limiter
        $dispatcher = new EventDispatcher();
        $capturedName = '';
        $dispatcher->addListener(\LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent::class, static function ($ev) use (&$capturedName): void {
            $capturedName = (string) ($ev->data['name'] ?? '');
            $ev->markHandled('OK');
        });
        $formPage = new BlockInstance('f1', 'core.form', 1, true, [
            'formName' => 'contact',
            'fields' => [['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true]],
        ]);
        $manager->publish($pageKey, 'admin', 'v1', [$formPage]);

        $allowLimiter = new class {
            public function create(string $key): object
            {
                return new class {
                    public function consume(int $tokens = 1): object
                    {
                        return new class {
                            public function isAccepted(): bool
                            {
                                return true;
                            }
                        };
                    }
                };
            }
        };
        $denyLimiter = new class {
            public function create(string $key): object
            {
                return new class {
                    public function consume(int $tokens = 1): object
                    {
                        return new class {
                            public function isAccepted(): bool
                            {
                                return false;
                            }
                        };
                    }
                };
            }
        };

        $ctrlAllowed = new PublicInteractionController($manager, $dispatcher, trackingEnabled: true, linkValidator: new \LiveUX\PageBuilderBundle\Security\LinkValidator(), formLimiter: $allowLimiter, trackLimiter: $allowLimiter);
        $reqCrlf = Request::create('/_liveux/pb/form/submit', 'POST', [
            '_pb_page' => $pageKey->toString(),
            '_pb_block' => 'f1',
            'name' => "Alice\r\nBcc: evil@example.com",
        ]);
        $reqCrlf->headers->set('Accept', 'application/json');
        self::assertSame(200, $ctrlAllowed->submitForm($reqCrlf)->getStatusCode());
        self::assertStringNotContainsString("\n", $capturedName);
        self::assertStringNotContainsString("\r", $capturedName);

        // Track interaction drops javascript: href when dispatching
        $trackedHref = 'unset';
        $dispatcher->addListener(\LiveUX\PageBuilderBundle\Event\BlockInteractionEvent::class, static function ($ev) use (&$trackedHref): void {
            $trackedHref = $ev->href;
        });
        $trackReq = Request::create('/_liveux/pb/track', 'POST', [], [], [], [], json_encode([
            'pageKey' => $pageKey->toString(),
            'blockId' => 'ban_lcp',
            'blockType' => 'core.image_banner',
            'href' => 'javascript:alert(1)',
        ], JSON_THROW_ON_ERROR));
        self::assertSame(204, $ctrlAllowed->trackInteraction($trackReq)->getStatusCode());
        self::assertSame('', $trackedHref);

        // Rate-limited controller returns 429 on form submit
        $ctrlLimited = new PublicInteractionController($manager, $dispatcher, formLimiter: $denyLimiter);
        self::assertSame(429, $ctrlLimited->submitForm($reqCrlf)->getStatusCode());
    }

    public function testPass24RenderHeadPublishedCacheKeyIsFirstFormReservedPrefixAuditFixesAndInMemoryFindUsages(): void
    {
        // 1. PageBuilderExtension::renderHead() returns '' on draft-only page and valid OG tags on published page
        $banner = new ImageBannerBlock();
        $cta = new CtaBlock();
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.image_banner' => static fn (): ImageBannerBlock => $banner,
                'core.cta' => static fn (): CtaBlock => $cta,
            ]),
            [
                'core.image_banner' => ['type' => 'core.image_banner', 'label' => 'Banner', 'group' => 'Hero', 'allowInSlots' => false],
                'core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Conversion', 'allowInSlots' => true],
            ],
        );
        $loader = new FilesystemLoader([dirname(__DIR__, 2) . '/templates']);
        $loader->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');
        $twig = new Environment($loader);
        $cachePool = new \Symfony\Component\Cache\Adapter\TagAwareAdapter(new \Symfony\Component\Cache\Adapter\ArrayAdapter());
        $visibilityFlag = true;
        $condRule = new class($visibilityFlag) implements \LiveUX\PageBuilderBundle\Contract\VisibilityRuleInterface {
            public function __construct(private bool &$flag)
            {
            }

            public function isVisible(BlockContext $context): bool
            {
                return $context->block->id !== 'cond_cta' || $this->flag;
            }
        };
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [$condRule], cache: $cachePool);

        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $ext = new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver());

        $draftOnlyKey = new PageKey('draft_only');
        $manager->saveDraft($draftOnlyKey, [new BlockInstance('c1', 'core.cta', 1, true, ['title' => 'Draft'])], 0, 'admin', ['title' => 'Draft SEO']);
        self::assertSame('', $ext->renderHead('draft_only'));

        $pubKey = new PageKey('published_head');
        $manager->publish($pubKey, 'admin', 'v1', [new BlockInstance('b1', 'core.cta', 1, true, ['title' => 'Live'])], null, [
            'title' => 'Live SEO Title',
            'description' => 'Live SEO Description',
        ]);
        $headHtml = $ext->renderHead('published_head');
        self::assertStringContainsString('<meta property="og:title" content="Live SEO Title">', $headHtml);
        self::assertStringContainsString('<meta property="og:type" content="website">', $headHtml);

        // 2. Cache key includes isFirst so hiding conditional predecessor promotes banner to fetchpriority="high" without stale cache hit
        $condBlock = new BlockInstance('cond_cta', 'core.cta', 1, true, ['title' => 'Promo', 'buttonLabel' => 'Go', 'buttonUrl' => '/go']);
        $banBlock = new BlockInstance('main_ban', 'core.image_banner', 1, true, ['desktopImage' => '/banner.jpg', 'alt' => 'Banner']);
        $htmlVisibleFirst = $renderer->renderBlocks($pubKey, [$condBlock, $banBlock]);
        self::assertStringContainsString('loading="lazy"', $htmlVisibleFirst);
        self::assertStringNotContainsString('fetchpriority="high"', $htmlVisibleFirst);

        $visibilityFlag = false;
        $htmlPromotedFirst = $renderer->renderBlocks($pubKey, [$condBlock, $banBlock]);
        self::assertStringContainsString('fetchpriority="high"', $htmlPromotedFirst);

        // 3. FormBlock rejects reserved _pb_* field names
        $normalized = FormBlock::normalizeFields([
            ['name' => '_pb_token', 'label' => 'Evil', 'type' => 'text'],
            ['name' => '_pb_hp', 'label' => 'Evil2', 'type' => 'text'],
            ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
        ]);
        self::assertCount(1, $normalized);
        self::assertSame('email', $normalized[0]['name']);

        // 4. Audit rule refinements + InMemoryStorage empty-prefix guard
        $schedRule = new ScheduleAndVisibilityAuditRule(new LocalDateTimeParser('UTC'));
        $broken = new BlockInstance('s1', 'core.cta', 1, true, ['title' => 'T'], schedule: ['startAt' => 'not-a-date', 'endAt' => '2030-01-01']);
        $fixed = $schedRule->fix($pubKey, [$broken], ScheduleAndVisibilityAuditRule::CODE_SCHEDULE_INVALID);
        self::assertNull($fixed[0]->schedule['startAt']);
        self::assertSame('2030-01-01', $fixed[0]->schedule['endAt']);

        $mediaRule = new MediaAndCtaAuditRule();
        $inactiveAb = new BlockInstance('ab0', 'core.ab_test', 1, false, ['experimentKey' => 'Hero Test']);
        $abA = new BlockInstance('ab1', 'core.ab_test', 1, true, ['experimentKey' => 'Hero Test']);
        $abB = new BlockInstance('ab2', 'core.ab_test', 1, true, ['experimentKey' => 'hero_test']);
        $mediaIssues = $mediaRule->audit($pubKey, [$inactiveAb, $abA, $abB]);
        self::assertCount(1, array_filter($mediaIssues, static fn ($i): bool => $i->code === MediaAndCtaAuditRule::CODE_DUPLICATE_AB_KEY));

        self::assertSame([], $storage->findUsages('media', '', true));
    }

    public function testPass25HeroBlankSlideFilterLogoCloudAuditAccessibilityAndBlockScalarSafety(): void
    {
        // 1. HeroSliderBlock skips completely blank active slides on storefront and renders empty cleanly
        $hero = new \LiveUX\PageBuilderBundle\Block\Core\HeroSliderBlock();
        $pageKey = new PageKey('home');
        $heroBlock = new BlockInstance('h1', 'core.hero_slider', 1, true, [
            'slides' => [
                ['desktopImage' => '/hero.jpg', 'title' => 'Real Slide', 'active' => true],
                ['desktopImage' => '', 'mobileImage' => '', 'title' => '', 'subtitle' => '', 'ctaLabel' => '', 'active' => true],
            ],
        ]);
        $storefrontResolved = $hero->resolve(new BlockContext($heroBlock, $pageKey, false, false, 0, 0));
        self::assertCount(1, $storefrontResolved['slides']);
        self::assertTrue($hero->shouldRender(new BlockContext($heroBlock, $pageKey, false, false, 0, 0), $storefrontResolved));

        $allBlankHero = new BlockInstance('h2', 'core.hero_slider', 1, true, [
            'slides' => [['desktopImage' => '', 'title' => '', 'active' => true]],
        ]);
        $blankResolved = $hero->resolve(new BlockContext($allBlankHero, $pageKey, false, false, 0, 0));
        self::assertFalse($hero->shouldRender(new BlockContext($allBlankHero, $pageKey, false, false, 0, 0), $blankResolved));

        // 2. MediaAndCtaAuditRule inspects raw 'image' key on core.logo_cloud and flags empty hero slides
        $auditRule = new MediaAndCtaAuditRule();
        $logoBlock = new BlockInstance('lg1', 'core.logo_cloud', 1, true, [
            'items' => [['image' => '/logo.svg', 'name' => '']],
        ]);
        $issues = $auditRule->audit($pageKey, [$heroBlock, $logoBlock]);
        $codes = array_map(static fn ($i): string => $i->code, $issues);
        self::assertContains(MediaAndCtaAuditRule::CODE_EMPTY_BLOCK, $codes);
        self::assertContains(MediaAndCtaAuditRule::CODE_MISSING_ALT, $codes);

        // 3. AbTestBlock & ColumnsBlock tolerate non-scalar corrupted fields without Array-to-string conversion warnings
        $ab = new \LiveUX\PageBuilderBundle\Block\Core\AbTestBlock();
        $corruptAb = new BlockInstance('abx', 'core.ab_test', 1, true, ['experimentKey' => ['bad'], 'splitPercent' => ['bad'], 'forceVariant' => ['bad']]);
        $abResolved = $ab->resolve(new BlockContext($corruptAb, $pageKey, false, false, 0, 0));
        self::assertIsString($abResolved['experimentKey']);
        self::assertSame(50, $abResolved['splitPercent']);

        $cols = new \LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock();
        $defs = $cols->getSlotDefinitions(new BlockInstance('colx', 'core.columns', 1, true, ['ratio' => ['bad']]));
        self::assertSame(['left' => 'Column 1 (Left)', 'right' => 'Column 2 (Right)'], $defs);
    }

    public function testPass26NumberFieldClampingImportDirtyStateLinkValidatorSlotFilteringAndTagNormalization(): void
    {
        $repeaterNumBlock = new class extends \LiveUX\PageBuilderBundle\Block\AbstractPageBlock {
            public function getSchema(): \LiveUX\PageBuilderBundle\Schema\BlockSchema
            {
                return \LiveUX\PageBuilderBundle\Schema\BlockSchema::create()
                    ->addNumber('limit', 'Limit', 5, 1, 10)
                    ->addRepeater('items', 'Items', [
                        new \LiveUX\PageBuilderBundle\Schema\FieldDefinition('qty', \LiveUX\PageBuilderBundle\Schema\FieldType::NUMBER, 'Qty', 2, options: ['min' => 1, 'max' => 10]),
                    ], [['qty' => 2]]);
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return '@LiveUXPageBuilder/blocks/default/core/spacer.html.twig';
            }
        };

        $cachedTagBlock = new class extends \LiveUX\PageBuilderBundle\Block\AbstractPageBlock implements \LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface {
            public int $renderCount = 0;

            public function getSchema(): \LiveUX\PageBuilderBundle\Schema\BlockSchema
            {
                return \LiveUX\PageBuilderBundle\Schema\BlockSchema::create()->addText('label', 'Label', 'Cached');
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return '@LiveUXPageBuilder/blocks/default/core/cta.html.twig';
            }

            public function resolve(BlockContext $context): array
            {
                ++$this->renderCount;

                return ['title' => 'T-' . $this->renderCount, 'subtitle' => '', 'buttonLabel' => 'Go', 'buttonUrl' => '/go', 'variant' => 'primary'];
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
                return [str_repeat('x', 150)];
            }
        };

        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.hero_slider' => static fn () => new \LiveUX\PageBuilderBundle\Block\Core\HeroSliderBlock(),
                'core.columns' => static fn () => new \LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock(),
                'core.cta' => static fn () => new CtaBlock(),
                'core.spacer' => static fn () => new \LiveUX\PageBuilderBundle\Block\Core\SpacerBlock(),
                'custom.num' => static fn () => $repeaterNumBlock,
                'custom.cached' => static fn () => $cachedTagBlock,
            ]),
            [
                'core.hero_slider' => ['type' => 'core.hero_slider', 'label' => 'Hero', 'group' => 'Hero', 'allowInSlots' => false],
                'core.columns' => ['type' => 'core.columns', 'label' => 'Columns', 'group' => 'Layout', 'allowInSlots' => false],
                'core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Conversion', 'allowInSlots' => true],
                'core.spacer' => ['type' => 'core.spacer', 'label' => 'Spacer', 'group' => 'Layout', 'allowInSlots' => true],
                'custom.num' => ['type' => 'custom.num', 'label' => 'Num', 'group' => 'Content', 'allowInSlots' => true],
                'custom.cached' => ['type' => 'custom.cached', 'label' => 'Cached', 'group' => 'Content', 'allowInSlots' => true],
            ],
        );

        $loader = new FilesystemLoader([dirname(__DIR__, 2) . '/templates']);
        $loader->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');
        $twig = new Environment($loader);
        $cachePool = new \Symfony\Component\Cache\Adapter\TagAwareAdapter(new \Symfony\Component\Cache\Adapter\ArrayAdapter());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, cache: $cachePool);

        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $twig->addExtension(new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver()));
        $home = new PageKey('pass26_page');
        $manager->saveDraft($home, [
            new BlockInstance('hero1', 'core.hero_slider', 1, true, ['intervalMs' => 5000]),
            new BlockInstance('num1', 'custom.num', 1, true, ['limit' => 5, 'items' => [['qty' => 2]]]),
        ], null, 'ed', ['title' => 'Initial Meta']);

        $editor = new PageEditorComponent($manager, $registry, $renderer, new PageAuditor([]));
        $editor->mount('pass26_page');

        // 1. Number field & repeater number field lookup and min/max clamping (regression test for FieldDefinition namespace & options['min'/'max'])
        $editor->updateField('hero1', 'intervalMs', '999999', 'number');
        self::assertSame(15000, $editor->getBlockInstances()[0]->data['intervalMs']);
        $editor->updateField('hero1', 'intervalMs', '500', 'number');
        self::assertSame(2000, $editor->getBlockInstances()[0]->data['intervalMs']);

        $editor->updateRepeaterItemField('num1', 'items', 0, 'qty', '42', 'number');
        self::assertSame(10, $editor->getBlockInstances()[1]->data['items'][0]['qty']);
        $editor->updateRepeaterItemField('num1', 'items', 0, 'qty', '-5', 'number');
        self::assertSame(1, $editor->getBlockInstances()[1]->data['items'][0]['qty']);

        $editor->saveDraft();
        self::assertFalse($editor->hasUnsavedChanges);

        // 2. Meta-only importJson must mark editor dirty
        $export = json_decode($editor->getExportJson(), true, 512, JSON_THROW_ON_ERROR);
        $export['meta']['title'] = 'Imported Meta';
        $editor->importJson(json_encode($export, JSON_THROW_ON_ERROR));
        self::assertTrue($editor->hasUnsavedChanges);
        self::assertSame('Imported Meta', $editor->getPageMeta()['title'] ?? null);

        // 3. LinkValidator accepts short emergency/local tel: numbers while blocking mailto:// / tel:// authority abuse
        $links = new \LiveUX\PageBuilderBundle\Security\LinkValidator();
        self::assertTrue($links->isSafe('tel:112'));
        self::assertTrue($links->isSafe('tel:911'));
        self::assertTrue($links->isSafe('tel:+90 (212) 444 12 34'));
        self::assertTrue($links->isSafe('mailto:info@example.com?subject=Test'));
        self::assertFalse($links->isSafe('mailto://evil.com'));
        self::assertFalse($links->isSafe('tel://evil.com'));

        // 4. PageRenderer ignores orphaned slots not defined by the active container configuration
        $colsBlock = new BlockInstance('cols1', 'core.columns', 1, true, ['ratio' => '50-50'], slots: [
            'left' => [new BlockInstance('c_left', 'core.cta', 1, true, ['title' => 'VISIBLE_LEFT', 'buttonLabel' => 'Go', 'buttonUrl' => '/go'])],
            'third' => [new BlockInstance('c_third', 'core.cta', 1, true, ['title' => 'ORPHAN_THIRD', 'buttonLabel' => 'Go', 'buttonUrl' => '/go'])],
        ]);
        $colsHtml = $renderer->renderBlocks($home, [$colsBlock]);
        self::assertStringContainsString('VISIBLE_LEFT', $colsHtml);
        self::assertStringNotContainsString('ORPHAN_THIRD', $colsHtml);

        // 5. Cache tags longer than 128 chars are normalized identically to PageBuilderCacheInvalidator so invalidation works
        $cachedBlock = new BlockInstance('cb1', 'custom.cached', 1, true, []);
        $firstHtml = $renderer->renderBlocks($home, [$cachedBlock]);
        $secondHtml = $renderer->renderBlocks($home, [$cachedBlock]);
        self::assertSame($firstHtml, $secondHtml);
        self::assertSame(1, $cachedTagBlock->renderCount);

        $invalidator = new \LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator($cachePool);
        self::assertTrue($invalidator->invalidateTags([str_repeat('x', 128)]));
        $thirdHtml = $renderer->renderBlocks($home, [$cachedBlock]);
        self::assertNotSame($firstHtml, $thirdHtml);
        self::assertSame(2, $cachedTagBlock->renderCount);
    }

    public function testPass31BlockInstanceBooleansAuditScalarGuardSchemaValidationAndSectionDeleteNoop(): void
    {
        // 1. BlockInstance::fromArray handles string 'false'/'0' and null device visibility cleanly
        $inst = BlockInstance::fromArray([
            'id' => 'b1',
            'type' => 'core.cta',
            'active' => 'false',
            'locked' => '0',
            'visibility' => ['desktop' => null, 'mobile' => 'true'],
        ]);
        self::assertFalse($inst->active);
        self::assertFalse($inst->locked);
        self::assertArrayNotHasKey('desktop', $inst->visibility);
        self::assertTrue($inst->visibility['mobile']);

        // 2. MediaAndCtaAuditRule tolerates array corruption in scalar fields without Array to string conversion
        $auditRule = new MediaAndCtaAuditRule();
        $corruptCta = new BlockInstance('c1', 'core.cta', 1, true, ['buttonLabel' => ['bad'], 'buttonUrl' => ['bad']]);
        $corruptBanner = new BlockInstance('ib1', 'core.image_banner', 1, true, ['desktopImage' => ['bad'], 'alt' => ['bad']]);
        $issues = $auditRule->audit(new PageKey('pass31'), [$corruptCta, $corruptBanner]);
        self::assertNotEmpty($issues);

        // 3. BlockSchema validates SELECT choices, ENTITY_PICKER multiple flag, and caps repeater depth at 4
        $schema = \LiveUX\PageBuilderBundle\Schema\BlockSchema::create()
            ->addSelect('variant', 'Variant', ['Primary' => 'primary', 'Ghost' => 'ghost'], 'primary')
            ->addEntityPicker('singleItem', 'Single', 'product', multiple: false)
            ->addEntityPicker('multiItems', 'Multi', 'product', multiple: true);
        $sanitized = $schema->sanitizeData([
            'variant' => 'invalid_choice',
            'singleItem' => ['p1', 'p2'],
            'multiItems' => 'p9, p10, p9, bad/id',
        ]);
        self::assertSame('primary', $sanitized['variant']);
        self::assertSame('p1', $sanitized['singleItem']);
        self::assertSame(['p9', 'p10'], $sanitized['multiItems']);

        // mobileImage-only hero slide without alt/title triggers CODE_MISSING_ALT
        $mobileHero = new BlockInstance('mh1', 'core.hero_slider', 1, true, [
            'slides' => [['mobileImage' => '/mobile.jpg', 'active' => true]],
        ]);
        $heroIssues = $auditRule->audit(new PageKey('pass32'), [$mobileHero]);
        self::assertContains(MediaAndCtaAuditRule::CODE_MISSING_ALT, array_map(static fn ($i): string => $i->code, $heroIssues));

        // 4. PageManager::deleteSection() is a no-op when sectionId does not exist
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $manager->saveSection(new BlockInstance('sec_real', 'core.cta'), 'Real Section', 'ed');
        $vBefore = $manager->load(PageKey::sections())?->version;
        $manager->deleteSection('non_existent_id', 'ed');
        $vAfter = $manager->load(PageKey::sections())?->version;
        self::assertSame($vBefore, $vAfter);
    }
}
