<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\PageBuilderBundle;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class Pass53AssetCompatTest extends TestCase
{
    public function testAssetsPackageJsonSupportsBothWebpackEncoreAndAssetMapper(): void
    {
        $assetsDir = dirname(__DIR__, 2) . '/assets';
        $raw = file_get_contents($assetsDir . '/package.json');
        self::assertIsString($raw);

        $pkg = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($pkg);
        self::assertSame('@liveux/page-builder-bundle', $pkg['name'] ?? null);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', (string) ($pkg['version'] ?? ''));
        self::assertSame('module', $pkg['type'] ?? null);
        self::assertIsArray($pkg['exports'] ?? null);
        self::assertSame('./package.json', $pkg['exports']['./package.json'] ?? null);
        self::assertIsArray($pkg['sideEffects'] ?? null);
        self::assertIsArray($pkg['peerDependencies'] ?? null);
        self::assertArrayHasKey('@hotwired/stimulus', $pkg['peerDependencies']);
        self::assertArrayHasKey('@symfony/ux-live-component', $pkg['peerDependencies']);
        self::assertArrayHasKey('@hotwired/stimulus', $pkg['symfony']['importmap'] ?? []);

        $expectedControllers = [
            'canvas' => 'liveux--page-builder--canvas',
            'entity-picker' => 'liveux--page-builder--entity-picker',
            'hierarchy-sorter' => 'liveux--page-builder--hierarchy-sorter',
        ];

        $controllers = $pkg['symfony']['controllers'] ?? [];
        self::assertIsArray($controllers);
        foreach ($expectedControllers as $key => $stimulusName) {
            self::assertArrayHasKey($key, $controllers);
            $cfg = $controllers[$key];
            self::assertSame($stimulusName, $cfg['name'] ?? null);
            self::assertSame('eager', $cfg['webpackMode'] ?? null);
            self::assertSame('eager', $cfg['fetch'] ?? null);
            self::assertTrue($cfg['enabled'] ?? false);
            self::assertFileExists($assetsDir . '/' . (string) ($cfg['main'] ?? ''));
        }

        foreach ($pkg['exports'] as $subpath => $target) {
            if (!is_string($target) || str_contains($target, '*')) {
                continue;
            }
            self::assertFileExists($assetsDir . '/' . ltrim($target, './'), sprintf('Export "%s" target missing.', (string) $subpath));
        }
    }

    public function testStudioLayoutRendersUnderWebpackEncoreWithoutImportmapOrAssetFunction(): void
    {
        $twig = $this->createStudioTwig(registerAssetFunction: false);
        $twig->addFunction(new TwigFunction('encore_entry_link_tags', static fn (string $entry): string => '<link rel="stylesheet" href="/build/' . $entry . '.css">', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('encore_entry_script_tags', static fn (string $entry): string => '<script defer src="/build/' . $entry . '.js"></script>', ['is_safe' => ['html']]));

        $html = $twig->render('studio/layout.html.twig', ['app' => ['request' => ['locale' => 'en']]]);

        self::assertStringContainsString('<body class="pb-root pb-studio-body">', $html);
        self::assertStringContainsString('<link rel="stylesheet" href="/build/app.css">', $html);
        self::assertStringContainsString('<script defer src="/build/app.js"></script>', $html);
        self::assertStringContainsString('pb-studio-brand-mark', $html);
        self::assertStringNotContainsString('@liveux/page-builder-bundle/', $html);
    }

    public function testStudioLayoutRendersUnderAssetMapper(): void
    {
        $twig = $this->createStudioTwig();
        $twig->addFunction(new TwigFunction('importmap', static fn (string $entry): string => '<script type="importmap" data-entry="' . $entry . '">{}</script>', ['is_safe' => ['html']]));

        $html = $twig->render('studio/layout.html.twig', ['app' => ['request' => ['locale' => 'tr']]]);

        self::assertStringContainsString('/assets/@liveux/page-builder-bundle/styles/page-builder-frontend.css', $html);
        self::assertStringContainsString('/assets/@liveux/page-builder-bundle/styles/page-builder.css', $html);
        self::assertStringContainsString('/assets/@liveux/page-builder-bundle/frontend/page-builder-frontend.js', $html);
        self::assertStringContainsString('<script type="importmap" data-entry="app">{}</script>', $html);
        self::assertStringContainsString('liveux-wordmark.jpg', $html);
    }

    public function testStudioLayoutRendersGracefullyWithNeitherAssetMapperNorEncore(): void
    {
        $twig = $this->createStudioTwig();

        $html = $twig->render('studio/layout.html.twig', ['app' => ['request' => ['locale' => 'ar']]]);

        self::assertStringContainsString('dir="rtl"', $html);
        self::assertStringContainsString('pb-studio-brand-mark', $html);
        self::assertStringNotContainsString('@liveux/page-builder-bundle/', $html);
    }

    public function testStudioLayoutDegradesGracefullyWhenEncoreEntrypointIsMissing(): void
    {
        $twig = $this->createStudioTwig();
        $twig->addFunction(new TwigFunction('encore_entry_link_tags', static function (): string {
            throw new \InvalidArgumentException('Could not find the entry "app".');
        }, ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('encore_entry_script_tags', static function (): string {
            throw new \InvalidArgumentException('Could not find the entry "app".');
        }, ['is_safe' => ['html']]));

        $html = $twig->render('studio/layout.html.twig', ['app' => ['request' => ['locale' => 'en']]]);

        self::assertStringContainsString('<body class="pb-root pb-studio-body">', $html);
        self::assertStringContainsString('pb-studio-brand-mark', $html);
    }

    public function testStudioLayoutDegradesGracefullyWhenStrictAssetManifestThrowsRuntimeException(): void
    {
        $twig = $this->createStudioTwig(registerAssetFunction: false);
        $twig->addFunction(new TwigFunction('importmap', static fn (string $entry): string => '<script type="importmap" data-entry="' . $entry . '">{}</script>', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('asset', static function (string $path): string {
            throw new \RuntimeException(sprintf('Asset "%s" not found in strict manifest.', $path));
        }));

        $html = $twig->render('studio/layout.html.twig', ['app' => ['request' => ['locale' => 'en']]]);

        self::assertStringContainsString('<body class="pb-root pb-studio-body">', $html);
        self::assertStringContainsString('pb-studio-brand-mark', $html);
        self::assertStringNotContainsString('@liveux/page-builder-bundle/', $html);
    }

    public function testPrependAssetMapperSupportsStandaloneAssetMapperBundleAndRespectsDisabledFlag(): void
    {
        $bundle = new PageBuilderBundle();
        $assetsRoot = dirname(__DIR__, 2) . '/assets';

        $createExt = static fn (string $alias): Extension => new class($alias) extends Extension {
            public function __construct(private readonly string $alias)
            {
            }

            public function getAlias(): string
            {
                return $this->alias;
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }
        };

        $builder = new ContainerBuilder();
        $builder->registerExtension($createExt('framework'));
        $builder->registerExtension($createExt('asset_mapper'));
        $builder->setParameter('kernel.bundles_metadata', [
            'FrameworkBundle' => ['path' => sys_get_temp_dir()],
            'AssetMapperBundle' => ['path' => sys_get_temp_dir()],
        ]);

        $instanceof = [];
        $loader = new PhpFileLoader($builder, new FileLocator(__DIR__));
        $configurator = new ContainerConfigurator($builder, $loader, $instanceof, __FILE__, __FILE__);
        $bundle->prependExtension($configurator, $builder);

        $assetMapperConfigs = $builder->getExtensionConfig('asset_mapper');
        self::assertNotEmpty($assetMapperConfigs);
        self::assertSame('@liveux/page-builder-bundle/controllers', $assetMapperConfigs[0]['paths'][$assetsRoot . '/controllers'] ?? null);
        self::assertSame('@liveux/page-builder-bundle/styles', $assetMapperConfigs[0]['paths'][$assetsRoot . '/styles'] ?? null);
        self::assertSame('@liveux/page-builder-bundle/frontend', $assetMapperConfigs[0]['paths'][$assetsRoot . '/frontend'] ?? null);
        self::assertSame('@liveux/page-builder-bundle/images', $assetMapperConfigs[0]['paths'][$assetsRoot . '/images'] ?? null);

        $disabledBuilder = new ContainerBuilder();
        $disabledBuilder->registerExtension($createExt('framework'));
        $disabledBuilder->registerExtension($createExt('asset_mapper'));
        $disabledBuilder->setParameter('kernel.bundles_metadata', [
            'FrameworkBundle' => ['path' => sys_get_temp_dir()],
            'AssetMapperBundle' => ['path' => sys_get_temp_dir()],
        ]);
        $disabledBuilder->prependExtensionConfig('asset_mapper', ['enabled' => false]);
        $disabledLoader = new PhpFileLoader($disabledBuilder, new FileLocator(__DIR__));
        $disabledConfigurator = new ContainerConfigurator($disabledBuilder, $disabledLoader, $instanceof, __FILE__, __FILE__);
        $bundle->prependExtension($disabledConfigurator, $disabledBuilder);

        $disabledConfigs = $disabledBuilder->getExtensionConfig('asset_mapper');
        self::assertCount(1, $disabledConfigs);
        self::assertArrayNotHasKey('paths', $disabledConfigs[0]);

        // Standalone asset_mapper works without kernel.bundles_metadata parameter
        $noMetaBuilder = new ContainerBuilder();
        $noMetaBuilder->registerExtension($createExt('asset_mapper'));
        $noMetaLoader = new PhpFileLoader($noMetaBuilder, new FileLocator(__DIR__));
        $noMetaCfg = new ContainerConfigurator($noMetaBuilder, $noMetaLoader, $instanceof, __FILE__, __FILE__);
        $bundle->prependExtension($noMetaCfg, $noMetaBuilder);
        self::assertArrayHasKey('paths', $noMetaBuilder->getExtensionConfig('asset_mapper')[0] ?? []);

        // Hyphenated framework.asset-mapper: false must also disable AssetMapper
        $hyphenDisabled = new ContainerBuilder();
        $hyphenDisabled->registerExtension($createExt('framework'));
        $hyphenDisabled->registerExtension($createExt('asset_mapper'));
        $hyphenDisabled->prependExtensionConfig('framework', ['asset-mapper' => false]);
        $hyphenLoader = new PhpFileLoader($hyphenDisabled, new FileLocator(__DIR__));
        $hyphenCfg = new ContainerConfigurator($hyphenDisabled, $hyphenLoader, $instanceof, __FILE__, __FILE__);
        $bundle->prependExtension($hyphenCfg, $hyphenDisabled);
        self::assertSame([], $hyphenDisabled->getExtensionConfig('asset_mapper'));

        // Missing asset_mapper extension + Symfony 8.2+ FrameworkBundle (no Resources/config/asset_mapper.php) must NOT prepend framework.asset_mapper
        $noExtBuilder = new ContainerBuilder();
        $noExtBuilder->registerExtension($createExt('framework'));
        $noExtBuilder->setParameter('kernel.bundles_metadata', [
            'FrameworkBundle' => ['path' => sys_get_temp_dir()],
            'AssetMapperBundle' => ['path' => sys_get_temp_dir()],
        ]);
        $noExtLoader = new PhpFileLoader($noExtBuilder, new FileLocator(__DIR__));
        $noExtCfg = new ContainerConfigurator($noExtBuilder, $noExtLoader, $instanceof, __FILE__, __FILE__);
        $bundle->prependExtension($noExtCfg, $noExtBuilder);
        self::assertSame([], $noExtBuilder->getExtensionConfig('framework'));
    }

    private function createStudioTwig(bool $registerAssetFunction = true): Environment
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/templates'), ['strict_variables' => true]);
        $registry = new BlockRegistry(new ServiceLocator([]), []);
        $manager = new PageManager(new InMemoryStorage(), new EventDispatcher());
        $renderer = new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig);

        $twig->addExtension(new PageBuilderExtension($manager, $renderer, new PassThroughImageResolver()));
        if ($registerAssetFunction) {
            $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => '/assets/' . ltrim($path, '/')));
        }
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/' . $route));

        return $twig;
    }
}
