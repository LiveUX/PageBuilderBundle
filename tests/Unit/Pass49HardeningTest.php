<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use Doctrine\DBAL\DriverManager;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Contract\BatchableBlockInterface;
use LiveUX\PageBuilderBundle\Contract\CacheableBlockInterface;
use LiveUX\PageBuilderBundle\Experiment\AbCookieResponseListener;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class Pass49HardeningTest extends TestCase
{
    public function testAbCookieResponseListenerMarksSubRequestPrivateWithoutDrainingPendingCookies(): void
    {
        $requestStack = new RequestStack();
        $mainRequest = Request::create('/landing');
        $subRequest = Request::create('/_fragment');
        $subRequest->attributes->set(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR, true);
        $requestStack->push($mainRequest);

        $assigner = new VariantAssigner($requestStack);
        $assigner->assign('hero_exp', 50);

        $listener = new AbCookieResponseListener($assigner);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subResponse = new Response('<div>fragment</div>');
        $subResponse->setPublic();
        $subResponse->setSharedMaxAge(600);
        $subResponse->setMaxAge(300);

        $listener(new ResponseEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST, $subResponse));

        self::assertTrue($subResponse->headers->hasCacheControlDirective('private'));
        self::assertTrue($subResponse->headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($subResponse->headers->hasCacheControlDirective('s-maxage'));
        self::assertFalse($subResponse->headers->hasCacheControlDirective('max-age'));
        self::assertContains('Cookie', $subResponse->getVary());
        self::assertSame([], $subResponse->headers->getCookies());

        $mainResponse = new Response('<html>page</html>');
        $listener(new ResponseEvent($kernel, $mainRequest, HttpKernelInterface::MAIN_REQUEST, $mainResponse));

        self::assertCount(1, $mainResponse->headers->getCookies());
        self::assertSame('pb_ab_hero_exp', $mainResponse->headers->getCookies()[0]->getName());
    }

    public function testUnrelatedCacheableSubRequestIsNotDegradedByAbTestOnMainRequest(): void
    {
        $requestStack = new RequestStack();
        $mainRequest = Request::create('/landing');
        $unrelatedSubRequest = Request::create('/_fragment/footer');
        $requestStack->push($mainRequest);

        $assigner = new VariantAssigner($requestStack);
        $assigner->assign('hero_exp', 50);

        $listener = new AbCookieResponseListener($assigner);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subResponse = new Response('<footer>static</footer>');
        $subResponse->setPublic();
        $subResponse->setSharedMaxAge(3600);

        $listener(new ResponseEvent($kernel, $unrelatedSubRequest, HttpKernelInterface::SUB_REQUEST, $subResponse));

        self::assertTrue($subResponse->headers->hasCacheControlDirective('public'));
        self::assertSame('3600', $subResponse->headers->getCacheControlDirective('s-maxage'));
        self::assertFalse($subResponse->headers->hasCacheControlDirective('private'));
    }

    public function testFormBlockForwardsAncestorAndSelfUtmParams(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create('/promo?utm_campaign=summer&utm_source=newsletter'));

        $urlGenerator = new class implements UrlGeneratorInterface {
            public array $capturedParams = [];

            public function setContext(RequestContext $context): void
            {
            }

            public function getContext(): RequestContext
            {
                return new RequestContext();
            }

            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                $this->capturedParams = $parameters;

                return '/_page-builder/form/submit?' . http_build_query($parameters);
            }
        };

        $formBlock = new FormBlock($urlGenerator, null, $requestStack);
        $block = new BlockInstance(
            id: 'form_1',
            type: 'core.form',
            data: ['form_name' => 'lead'],
            visibility: ['utm' => 'utm_source=newsletter'],
        );

        $resolved = $formBlock->resolve(new BlockContext(
            block: $block,
            pageKey: new PageKey('promo'),
            requestContext: ['_pb_ancestor_utms' => ['summer']],
        ));

        self::assertSame('summer', $urlGenerator->capturedParams['utm_campaign'] ?? null);
        self::assertSame('newsletter', $urlGenerator->capturedParams['utm_source'] ?? null);
        self::assertStringContainsString('utm_campaign=summer', (string) $resolved['actionUrl']);
        self::assertStringContainsString('utm_source=newsletter', (string) $resolved['actionUrl']);
    }

    public function testBatchableBlockStillGetsPreloadedWhenFirstBlockRendersEmptyAndIsFirstFlips(): void
    {
        $emptyFirstBlock = new class extends AbstractPageBlock {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function resolve(BlockContext $context): array
            {
                return [];
            }

            public function shouldRender(BlockContext $context, array $resolvedData): bool
            {
                return false;
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'empty.html.twig';
            }
        };

        $batchableBlock = new class extends AbstractPageBlock implements BatchableBlockInterface, CacheableBlockInterface {
            public function getSchema(): BlockSchema
            {
                return BlockSchema::create();
            }

            public function preload(array $blocks, PageKey $pageKey): array
            {
                $out = [];
                foreach ($blocks as $block) {
                    $out[$block->id] = 'loaded:' . $block->id;
                }

                return $out;
            }

            public function resolve(BlockContext $context): array
            {
                return ['loaded' => $context->preloadedData[$context->block->id] ?? 'MISSING'];
            }

            public function shouldRender(BlockContext $context, array $resolvedData): bool
            {
                return true;
            }

            public function getTemplate(BlockContext $context): ?string
            {
                return 'batch.html.twig';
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
            new ServiceLocator([
                'test.empty' => static fn (): object => $emptyFirstBlock,
                'test.batch' => static fn (): object => $batchableBlock,
            ]),
            [
                'test.empty' => ['type' => 'test.empty', 'label' => 'Empty', 'group' => 'Test'],
                'test.batch' => ['type' => 'test.batch', 'label' => 'Batch', 'group' => 'Test'],
            ],
        );

        $pageKey = new PageKey('flip_test');
        $blocks = [
            new BlockInstance(id: 'b_first', type: 'test.empty'),
            new BlockInstance(id: 'b_second', type: 'test.batch'),
            new BlockInstance(id: 'b_third', type: 'test.batch'),
        ];

        $twig = new Environment(new ArrayLoader([
            'empty.html.twig' => '',
            'batch.html.twig' => '[{{ block.id }}={{ data.loaded }}|first={{ is_first ? 1 : 0 }}]',
        ]));
        $cache = new TagAwareAdapter(new ArrayAdapter());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig, [], null, 2, $cache);

        // First render with a non-empty first block so b_second is cached with isFirst=false
        $nonEmptyFirst = new BlockInstance(id: 'b_first_warm', type: 'test.batch');
        $renderer->renderBlocks($pageKey, [$nonEmptyFirst, $blocks[1]]);

        // Second render: b_first misses cache and renders empty -> b_second flips to isFirst=true while b_third is preloaded!
        $html = $renderer->renderBlocks($pageKey, $blocks);

        self::assertStringContainsString('[b_second=loaded:b_second|first=1]', $html);
        self::assertStringContainsString('[b_third=loaded:b_third|first=0]', $html);
    }

    public function testDoctrineDbalStorageLoadPublishedSummariesUsesDistinctNamedParams(): void
    {
        $conn = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalStorage($conn, 'pb_p49_');
        $key = new PageKey('summary_test');
        $storage->saveDraft($key, [new BlockInstance(id: 'b1', type: 'core.cta')]);
        $storage->publish($key);

        $summaries = $storage->loadPublishedSummaries();
        self::assertCount(1, $summaries);
        self::assertSame($key->toString(), $summaries[0]['key']->toString());
    }
}
