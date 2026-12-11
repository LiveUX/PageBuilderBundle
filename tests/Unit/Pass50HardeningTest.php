<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use DateTimeImmutable;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\PageBuilderBundle;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Preview\PreviewResponseListener;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class Pass50HardeningTest extends TestCase
{
    public function testPreviewTokenRejectsMalformedSignatureAndOversizedExpiryAndSupportsClock(): void
    {
        $now = new DateTimeImmutable('2026-06-01T12:00:00+00:00');
        $clock = new class($now) implements ClockInterface {
            public function __construct(public DateTimeImmutable $current)
            {
            }

            public function now(): DateTimeImmutable
            {
                return $this->current;
            }
        };

        $service = new PreviewTokenService('super-secret-key', $clock);
        $pageKey = new PageKey('home', 'en', 'default');

        $token = $service->generateToken($pageKey, 120);
        self::assertTrue($service->isValid($token, $pageKey));

        // Non-hex or wrong-length signature rejected before HMAC computation
        [$payload] = explode('.', $token, 2);
        self::assertFalse($service->isValid($payload . '.not-a-valid-hex-sig', $pageKey));
        self::assertFalse($service->isValid($payload . '.' . str_repeat('z', 64), $pageKey));

        // Oversized expiry (> 12 digits) rejected even with valid signature
        $hugePayload = rtrim(strtr(base64_encode($pageKey->toString() . '|999999999999999999999'), '+/', '-_'), '=');
        $hugeSig = hash_hmac('sha256', 'liveux_pb_preview:v1:' . $hugePayload, 'super-secret-key');
        self::assertFalse($service->isValid($hugePayload . '.' . $hugeSig, $pageKey));

        // Advancing clock past TTL expires token deterministically
        $clock->current = $now->modify('+121 seconds');
        self::assertFalse($service->isValid($token, $pageKey));
    }

    public function testTrackInteractionSetsNoStoreHeadersAndRejectsDeeplyNestedJson(): void
    {
        $dispatcher = new EventDispatcher();
        $manager = new PageManager(new InMemoryStorage(), $dispatcher);
        $controller = new PublicInteractionController($manager, $dispatcher, trackingEnabled: true);

        $deepJson = str_repeat('{"a":', 12) . '1' . str_repeat('}', 12);
        $request = Request::create('/pb/track', 'POST', content: $deepJson);
        $response = $controller->trackInteraction($request);

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testPreviewResponseListenerSetsPragmaAndNoSniff(): void
    {
        $listener = new PreviewResponseListener();
        $request = Request::create('/preview');
        $request->attributes->set(PreviewContext::REQUEST_ATTRIBUTE, true);
        $response = new Response('draft');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        $listener($event);

        self::assertSame('no-cache', $response->headers->get('Pragma'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    }

    public function testAssetPackageJsonDeclaresStimulusControllersForWebpackEncore(): void
    {
        $packageJsonPath = dirname(__DIR__, 2) . '/assets/package.json';
        self::assertFileExists($packageJsonPath);

        $decoded = json_decode((string) file_get_contents($packageJsonPath), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('@liveux/page-builder-bundle', $decoded['name'] ?? null);
        self::assertArrayHasKey('canvas', $decoded['symfony']['controllers'] ?? []);
        self::assertArrayHasKey('entity-picker', $decoded['symfony']['controllers'] ?? []);
        self::assertArrayHasKey('hierarchy-sorter', $decoded['symfony']['controllers'] ?? []);
    }

    public function testPrependSkipsAssetMapperWhenDisabledInFrameworkConfig(): void
    {
        $bundle = new PageBuilderBundle();
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.bundles_metadata', [
            'FrameworkBundle' => ['path' => dirname(__DIR__, 2)],
        ]);
        $builder->prependExtensionConfig('framework', [
            'asset_mapper' => ['enabled' => false],
        ]);

        $ref = new \ReflectionMethod($bundle, 'isAssetMapperAvailable');
        self::assertFalse($ref->invoke($bundle, $builder));
    }
}
