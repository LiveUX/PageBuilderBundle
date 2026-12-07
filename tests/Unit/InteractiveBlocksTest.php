<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Block\Core\AbTestBlock;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\Event\BlockInteractionEvent;
use LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent;
use LiveUX\PageBuilderBundle\Experiment\AbCookieResponseListener;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class InteractiveBlocksTest extends TestCase
{
    public function testFormBlockSubmissionValidationHoneypotAndCsrf(): void
    {
        $storage = new InMemoryStorage();
        $dispatcher = new EventDispatcher();
        $manager = new PageManager($storage, $dispatcher);

        $formBlock = new FormBlock();
        $instance = new BlockInstance('blk_form1', 'core.form', 1, true, $formBlock->getDefaultData());
        $key = new PageKey('contact');
        $manager->publish($key, 'admin', 'init', [$instance]);

        $received = [];
        $dispatcher->addListener(PageFormSubmittedEvent::class, static function (PageFormSubmittedEvent $e) use (&$received): void {
            $received[] = $e;
            $e->markHandled('Custom listener reply!');
        });

        $csrf = new class implements CsrfTokenManagerInterface {
            public function getToken(string $tokenId): CsrfToken
            {
                return new CsrfToken($tokenId, 'valid-tok-' . $tokenId);
            }

            public function refreshToken(string $tokenId): CsrfToken
            {
                return $this->getToken($tokenId);
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function isTokenValid(CsrfToken $token): bool
            {
                return $token->getValue() === 'valid-tok-' . $token->getId();
            }
        };

        $controller = new PublicInteractionController($manager, $dispatcher, $csrf, null, true);

        // 1. Invalid CSRF -> 403
        $badCsrfReq = Request::create('/_liveux-pb/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'blk_form1',
            '_pb_token' => 'wrong',
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'message' => 'Hello',
        ]);
        $badCsrfReq->headers->set('Accept', 'application/json');
        self::assertSame(403, $controller->submitForm($badCsrfReq)->getStatusCode());

        // 2. Honeypot filled -> 200 ok, zero events dispatched
        $botReq = Request::create('/_liveux-pb/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'blk_form1',
            '_pb_token' => 'valid-tok-liveux_pb_form_blk_form1',
            '_pb_hp' => 'http://spam.example',
            'name' => 'Bot',
        ]);
        $botReq->headers->set('Accept', 'application/json');
        $botRes = $controller->submitForm($botReq);
        self::assertSame(200, $botRes->getStatusCode());
        self::assertCount(0, $received);

        // 3. Invalid email -> 422 with field error
        $invalidReq = Request::create('/_liveux-pb/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'blk_form1',
            '_pb_token' => 'valid-tok-liveux_pb_form_blk_form1',
            'name' => 'Ada',
            'email' => 'not-an-email',
            'message' => '',
        ]);
        $invalidReq->headers->set('Accept', 'application/json');
        $invalidRes = $controller->submitForm($invalidReq);
        self::assertSame(422, $invalidRes->getStatusCode());
        $invalidPayload = json_decode((string) $invalidRes->getContent(), true);
        self::assertArrayHasKey('email', $invalidPayload['errors']);
        self::assertArrayHasKey('message', $invalidPayload['errors']);

        // 4. Valid submission -> 200 ok + event dispatched + custom message returned
        $okReq = Request::create('/_liveux-pb/form/submit', 'POST', [
            '_pb_page' => $key->toString(),
            '_pb_block' => 'blk_form1',
            '_pb_token' => 'valid-tok-liveux_pb_form_blk_form1',
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'message' => 'Need 500 branded notebooks.',
            'unexpected_extra' => 'ignored',
        ]);
        $okReq->headers->set('Accept', 'application/json');
        $okRes = $controller->submitForm($okReq);
        self::assertSame(200, $okRes->getStatusCode());
        $okPayload = json_decode((string) $okRes->getContent(), true);
        self::assertTrue($okPayload['ok']);
        self::assertSame('Custom listener reply!', $okPayload['message']);
        self::assertCount(1, $received);
        self::assertSame('contact', $received[0]->formName);
        self::assertArrayNotHasKey('unexpected_extra', $received[0]->data);
    }

    public function testAbTestRendersOnlyActiveVariantOnStorefrontAndSetsStickyCookie(): void
    {
        $stack = new RequestStack();
        $request = Request::create('/');
        $stack->push($request);

        $assigner = new VariantAssigner($stack);
        $ab = new AbTestBlock($assigner);
        $cta = new CtaBlock(new LinkValidator());
        $registry = new BlockRegistry(
            new ServiceLocator([
                'core.ab_test' => static fn (): AbTestBlock => $ab,
                'core.cta' => static fn (): CtaBlock => $cta,
            ]),
            [
                'core.ab_test' => ['type' => 'core.ab_test', 'label' => 'A/B Test Experiment', 'group' => 'Interactive', 'allowInSlots' => false],
                'core.cta' => ['type' => 'core.cta', 'label' => 'Call to Action Strip', 'group' => 'Conversion', 'allowInSlots' => true],
            ],
        );

        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());
        $loader = new FilesystemLoader();
        $loader->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');
        $twig = new Environment($loader);
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);
        $twig->addExtension(new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver()));

        $abBlock = new BlockInstance(
            id: 'blk_ab1',
            type: 'core.ab_test',
            schemaVersion: 1,
            active: true,
            data: ['experimentKey' => 'hero_cta', 'splitPercent' => 100, 'forceVariant' => 'auto'],
            slots: [
                'a' => [new BlockInstance('blk_a', 'core.cta', 1, true, ['title' => 'Control Copy A'])],
                'b' => [new BlockInstance('blk_b', 'core.cta', 1, true, ['title' => 'Challenger Copy B'])],
            ],
        );

        // Editor sees BOTH slots
        $editorHtml = $renderer->renderSingleBlock(new PageKey('home'), $abBlock, 0, 0, true);
        self::assertStringContainsString('Control Copy A', $editorHtml);
        self::assertStringContainsString('Challenger Copy B', $editorHtml);

        // Storefront (100% B) renders ONLY Variant B and queues cookie pb_ab_hero_cta=b
        $storeHtml = $renderer->renderSingleBlock(new PageKey('home'), $abBlock, 0, 0, false);
        self::assertStringNotContainsString('Control Copy A', $storeHtml);
        self::assertStringContainsString('Challenger Copy B', $storeHtml);
        self::assertStringContainsString('data-pb-exp="hero_cta"', $storeHtml);
        self::assertStringContainsString('data-pb-variant="b"', $storeHtml);

        // Response listener persists sticky cookie & sets Vary: Cookie
        $kernel = $this->createStub(HttpKernelInterface::class);
        $response = new Response($storeHtml);
        (new AbCookieResponseListener($assigner))(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        self::assertContains('Cookie', $response->getVary());
        $cookies = $response->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame('pb_ab_hero_cta', $cookies[0]->getName());
        self::assertSame('b', $cookies[0]->getValue());

        // Subsequent request carrying cookie 'a' sticks to Variant A even with splitPercent=100
        $assigner->reset();
        $stack->pop();
        $stack->push(Request::create('/', 'GET', [], ['pb_ab_hero_cta' => 'a']));
        $stickyHtml = $renderer->renderSingleBlock(new PageKey('home'), $abBlock, 0, 0, false);
        self::assertStringContainsString('Control Copy A', $stickyHtml);
        self::assertStringNotContainsString('Challenger Copy B', $stickyHtml);
    }

    public function testTrackingBeaconDispatchesBlockInteractionEventAndEnforcesSizeLimit(): void
    {
        $dispatcher = new EventDispatcher();
        $events = [];
        $dispatcher->addListener(BlockInteractionEvent::class, static function (BlockInteractionEvent $e) use (&$events): void {
            $events[] = $e;
        });

        $manager = new PageManager(new InMemoryStorage(), $dispatcher);
        $controller = new PublicInteractionController($manager, $dispatcher, null, null, true);

        $validReq = Request::create('/_liveux-pb/track', 'POST', [], [], [], [], json_encode([
            'pageKey' => 'home:default:default:default',
            'blockId' => 'blk_b',
            'blockType' => 'core.cta',
            'experiment' => 'hero_cta',
            'variant' => 'b',
            'href' => '/pricing',
            'label' => 'Start Free Trial',
        ], JSON_THROW_ON_ERROR));

        self::assertSame(204, $controller->trackInteraction($validReq)->getStatusCode());
        self::assertCount(1, $events);
        self::assertSame('hero_cta', $events[0]->experiment);
        self::assertSame('b', $events[0]->variant);
        self::assertSame('/pricing', $events[0]->href);

        // Oversized payload is ignored safely
        $hugeReq = Request::create('/_liveux-pb/track', 'POST', [], [], [], [], str_repeat('a', 3000));
        self::assertSame(204, $controller->trackInteraction($hugeReq)->getStatusCode());
        self::assertCount(1, $events);

        // Tracking disabled ignores beacons
        $disabledController = new PublicInteractionController($manager, $dispatcher, null, null, false);
        self::assertSame(204, $disabledController->trackInteraction($validReq)->getStatusCode());
        self::assertCount(1, $events);
    }
}
