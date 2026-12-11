<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Auditor\Rule\BlockIntegrityAuditRule;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Block\Core\HeroSliderBlock;
use LiveUX\PageBuilderBundle\Command\ExportPageCommand;
use LiveUX\PageBuilderBundle\Command\ImportPageCommand;
use LiveUX\PageBuilderBundle\Command\PublishScheduledCommand;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\DependencyInjection\Compiler\PageBlockPass;
use LiveUX\PageBuilderBundle\Event\PagePublishedEvent;
use LiveUX\PageBuilderBundle\Experiment\AbCookieResponseListener;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\ReferenceExtractor;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;

final class Pass45HardeningTest extends TestCase
{
    public function testAbCookieResponseListenerStripsSMaxAgeAndMaxAgeOnTargetedResponses(): void
    {
        $request = Request::create('https://shop.example/');
        $request->attributes->set(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR, true);
        $response = new Response('<html></html>');
        $response->setPublic();
        $response->setMaxAge(300);
        $response->setSharedMaxAge(3600);

        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);

        (new AbCookieResponseListener(new VariantAssigner()))($event);

        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('s-maxage'));
        self::assertFalse($response->headers->hasCacheControlDirective('max-age'));
        self::assertContains('Cookie', $response->getVary());
    }

    public function testImportAndExportCommandsRejectInvalidOrMissingKeys(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, $this->nullDispatcher());
        $manager->saveDraft(new PageKey('home'), [new BlockInstance('h1', 'core.cta')]);

        $exportCmd = new ExportPageCommand($storage);
        $exportOut = new BufferedOutput();
        self::assertSame(Command::FAILURE, $exportCmd->run(new ArrayInput(['pageKey' => '???']), $exportOut));

        $tmpFile = sys_get_temp_dir() . '/pb_pass45_' . bin2hex(random_bytes(4)) . '.json';
        try {
            // Raw list without --key must fail instead of silently overwriting 'home'
            file_put_contents($tmpFile, json_encode([['id' => 'x1', 'type' => 'core.cta']], JSON_THROW_ON_ERROR));
            $importCmd = new ImportPageCommand($manager);
            self::assertSame(Command::FAILURE, $importCmd->run(new ArrayInput(['file' => $tmpFile]), new BufferedOutput()));

            // Non-ASCII invalid key must fail
            file_put_contents($tmpFile, json_encode(['key' => '???', 'blocks' => []], JSON_THROW_ON_ERROR));
            self::assertSame(Command::FAILURE, $importCmd->run(new ArrayInput(['file' => $tmpFile]), new BufferedOutput()));

            // Explicit --key works cleanly on raw block list
            file_put_contents($tmpFile, json_encode([['id' => 'x1', 'type' => 'core.cta']], JSON_THROW_ON_ERROR));
            self::assertSame(Command::SUCCESS, $importCmd->run(new ArrayInput(['file' => $tmpFile, '--key' => 'landing']), new BufferedOutput()));
            self::assertNotNull($storage->load(new PageKey('landing')));
            self::assertSame('h1', $storage->load(new PageKey('home'))?->draftBlocks[0]->id, 'Homepage must remain untouched.');
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testPublishDueSchedulesIsolatesPerPageFailures(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                if ($event instanceof PagePublishedEvent && $event->document->key->code === 'page_a') {
                    throw new \RuntimeException('Simulated listener failure');
                }

                return $event;
            }
        };

        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, $dispatcher);
        $past = new \DateTimeImmutable('-5 minutes');
        $manager->schedulePublish(new PageKey('page_a'), $past, [new BlockInstance('a1', 'core.cta')]);
        $manager->schedulePublish(new PageKey('page_b'), $past, [new BlockInstance('b1', 'core.cta')]);

        $cmd = new PublishScheduledCommand($manager);
        $out = new BufferedOutput();
        $exitCode = $cmd->run(new ArrayInput([]), $out);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertNotNull($storage->load(new PageKey('page_b'))?->publishedBlocks, 'Second due page must still publish when first fails.');
    }

    public function testHeroSliderAndCtaBlockShouldRenderSkipEmptyOrInvalidContent(): void
    {
        $key = new PageKey('empty_check');

        $hero = new HeroSliderBlock();
        $badSlideBlock = new BlockInstance('h1', 'core.hero_slider', 1, true, [
            'slides' => [
                ['desktopImage' => 'javascript:alert(1)', 'mobileImage' => '../secret.jpg', 'title' => '', 'subtitle' => '', 'ctaLabel' => 'Click', 'ctaUrl' => 'javascript:alert(1)', 'active' => true],
            ],
        ]);
        $heroCtx = new BlockContext($badSlideBlock, $key);
        $heroData = $hero->resolve($heroCtx);
        self::assertFalse($hero->shouldRender($heroCtx, $heroData), 'Hero slide with only invalid image/CTA URL must not render an empty box.');

        $cta = new CtaBlock();
        $emptyCtaBlock = new BlockInstance('c1', 'core.cta', 1, true, [
            'title' => '',
            'subtitle' => '',
            'buttonLabel' => 'Go',
            'buttonUrl' => 'javascript:evil()',
        ]);
        $ctaCtx = new BlockContext($emptyCtaBlock, $key);
        $ctaData = $cta->resolve($ctaCtx);
        self::assertFalse($cta->shouldRender($ctaCtx, $ctaData), 'CTA with empty text and rejected URL must not render.');
    }

    public function testWorkerResetInterfacesAndParameterizedCompilerPassClass(): void
    {
        self::assertTrue(is_subclass_of(BlockIntegrityAuditRule::class, ResetInterface::class));
        self::assertTrue(is_subclass_of(ReferenceExtractor::class, ResetInterface::class));
        self::assertTrue(is_subclass_of(DefaultTemplateResolver::class, ResetInterface::class));

        $container = new ContainerBuilder();
        $container->setParameter('app.cta_block.class', CtaBlock::class);
        $container->register(BlockRegistry::class);
        $def = new Definition('%app.cta_block.class%');
        $def->addTag(PageBlockPass::TAG);
        $container->setDefinition('app.param_cta', $def);

        (new PageBlockPass())->process($container);
        $metaMap = $container->getDefinition(BlockRegistry::class)->getArgument('$metadataMap');
        self::assertArrayHasKey('core.cta', $metaMap);
    }

    public function testArrayShapedCookiesAndQueryParamsDoNotThrowBadRequestException(): void
    {
        // 1. FormBlock::resolveActionUrl() with ?pb_preview[]=x and ?utm_campaign[]=x
        $stack = new RequestStack();
        $stack->push(Request::create('https://shop.example/?pb_preview[]=x&utm_campaign[]=summer'));
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturn('/form/submit');
        $formBlock = new FormBlock($urlGen, null, $stack);
        $resolved = $formBlock->resolve(new BlockContext(
            new BlockInstance('f1', 'core.form', 1, true, [], visibility: ['utm' => 'summer']),
            new PageKey('home'),
            isPreview: true,
        ));
        self::assertSame('/form/submit', $resolved['actionUrl']);

        // 2. PublicInteractionController with Cookie: pb_ab_hero[]=a
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, $this->nullDispatcher());
        $key = new PageKey('ab_cookie_arr');
        $form = new BlockInstance('f1', 'core.form', 1, true, ['fields' => [['name' => 'msg', 'label' => 'Msg', 'type' => 'text', 'required' => true]]]);
        $ab = new BlockInstance('ab1', 'core.ab_test', 1, true, ['experimentKey' => 'hero', 'splitPercent' => 50], ['a' => [$form]]);
        $manager->publish($key, 'admin', 'v1', [$ab]);

        $ctrl = new PublicInteractionController($manager, $this->nullDispatcher());
        $req = Request::create(
            '/form/submit',
            'POST',
            ['_pb_page' => $key->toString(), '_pb_block' => 'f1', 'msg' => 'hello'],
            ['pb_ab_hero' => ['a']],
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        );
        self::assertSame(200, $ctrl->submitForm($req)->getStatusCode());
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
}
