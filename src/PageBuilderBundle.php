<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle;

use Doctrine\DBAL\Connection;
use LiveUX\FileManagerBundle\Usage\AssetUsageCheckerInterface;
use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Event\MenuSavedEvent;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\PageBuilderBundle\Attribute\AsHierarchyProvider;
use LiveUX\PageBuilderBundle\Attribute\AsPageAuditRule;
use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Bridge\FileManager\PageBuilderAssetUsageChecker;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBlock;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBuilderStudioBridge;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuCacheInvalidationListener;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MissingMenuAuditRule;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\PageBuilderMenuSource;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use LiveUX\PageBuilderBundle\Command\DoctorCommand;
use LiveUX\PageBuilderBundle\Contract\EntityPickerProviderInterface;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Contract\VisibilityRuleInterface;
use LiveUX\PageBuilderBundle\DependencyInjection\Compiler\HierarchyProviderPass;
use LiveUX\PageBuilderBundle\DependencyInjection\Compiler\LiveUXProfilerHubPass;
use LiveUX\PageBuilderBundle\DependencyInjection\Compiler\PageBlockPass;
use LiveUX\PageBuilderBundle\DependencyInjection\Configuration;
use LiveUX\PageBuilderBundle\Event\PageDeletedEvent;
use LiveUX\PageBuilderBundle\Event\PagePublishedEvent;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\JsonFileStorage;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class PageBuilderBundle extends AbstractBundle
{
    public const string VERSION = '0.1.4';

    protected string $extensionAlias = Configuration::ALIAS;

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new PageBlockPass());
        $container->addCompilerPass(new HierarchyProviderPass());
        $container->addCompilerPass(new LiveUXProfilerHubPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $configuration = new Configuration();
        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();
        $definition->rootNode()->children()->end();

        foreach ($rootNode->getChildNodeDefinitions() as $childNode) {
            $definition->rootNode()->append($childNode);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->parameters()->set('liveux_page_builder.ui_preset', (string) ($config['ui_preset'] ?? 'default'));
        $container->parameters()->set('liveux_page_builder.max_slot_depth', (int) ($config['max_slot_depth'] ?? 2));
        $container->parameters()->set('liveux_page_builder.security.editor_role', (string) ($config['security']['editor_role'] ?? 'ROLE_ADMIN'));
        $container->parameters()->set('liveux_page_builder.security.raw_html_role', (string) ($config['security']['raw_html_role'] ?? 'ROLE_SUPER_ADMIN'));
        $container->parameters()->set('liveux_page_builder.security.allow_raw_html', (bool) ($config['security']['allow_raw_html'] ?? false));
        $container->parameters()->set('liveux_page_builder.timezone', is_string($config['timezone'] ?? null) ? $config['timezone'] : null);
        $container->parameters()->set('liveux_page_builder.preview.url_patterns', is_array($config['preview']['url_patterns'] ?? null) ? $config['preview']['url_patterns'] : []);
        $container->parameters()->set('liveux_page_builder.preview.ttl_seconds', (int) ($config['preview']['ttl_seconds'] ?? 3600));
        $container->parameters()->set('liveux_page_builder.tracking.enabled', (bool) ($config['tracking']['enabled'] ?? false));
        $container->parameters()->set('liveux_page_builder.tracking.endpoint', (string) ($config['tracking']['endpoint'] ?? ''));

        $container->import('../config/services.php');

        $rawCachePool = array_key_exists('cache_pool', $config) ? $config['cache_pool'] : 'cache.app';
        $cachePool = is_string($rawCachePool) ? trim($rawCachePool) : '';
        $cacheArg = $cachePool !== '' ? service($cachePool)->nullOnInvalid() : null;
        $container->services()
            ->get(PageRenderer::class)
            ->arg('$cache', $cacheArg);
        if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
            $container->services()
                ->get(DoctorCommand::class)
                ->arg('$cache', $cacheArg);
        }
        $container->services()
            ->get(PageBuilderCacheInvalidator::class)
            ->arg('$cache', $cacheArg);

        $formLimiterId = is_string($config['rate_limiters']['form'] ?? null) ? trim($config['rate_limiters']['form']) : '';
        $trackLimiterId = is_string($config['rate_limiters']['track'] ?? null) ? trim($config['rate_limiters']['track']) : '';
        $publicCtrlDef = $container->services()->get(PublicInteractionController::class);
        if ($formLimiterId !== '') {
            $publicCtrlDef->arg('$formLimiter', service($formLimiterId));
        }
        if ($trackLimiterId !== '') {
            $publicCtrlDef->arg('$trackLimiter', service($trackLimiterId));
        }

        $builder->registerAttributeForAutoconfiguration(
            AsPageBlock::class,
            static function (ChildDefinition $definition): void {
                $definition->addTag(PageBlockPass::TAG);
            },
        );

        $builder->registerAttributeForAutoconfiguration(
            AsHierarchyProvider::class,
            static function (ChildDefinition $definition): void {
                $definition->addTag(HierarchyProviderPass::TAG);
            },
        );

        $builder->registerAttributeForAutoconfiguration(
            AsPageAuditRule::class,
            static function (ChildDefinition $definition, AsPageAuditRule $attribute): void {
                $definition->addTag('liveux_page_builder.audit_rule', ['priority' => $attribute->priority]);
            },
        );

        $builder->registerForAutoconfiguration(VisibilityRuleInterface::class)
            ->addTag('liveux_page_builder.visibility_rule');

        $builder->registerForAutoconfiguration(EntityPickerProviderInterface::class)
            ->addTag('liveux_page_builder.entity_picker');

        $this->configureStorage($config['storage'] ?? [], $container);
        $this->registerOptionalFileManagerBridge($container, $builder);
        $this->registerOptionalMenuBuilderBridge($config['menu_builder'] ?? [], $container, $builder);
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $this->prependAssetMapper($builder);
        $this->prependTwig($builder);
    }

    /**
     * @param array<string, mixed> $storageConfig
     */
    private function configureStorage(array $storageConfig, ContainerConfigurator $container): void
    {
        $driver = (string) ($storageConfig['driver'] ?? 'doctrine_dbal');

        if ($driver === 'memory') {
            $container->services()
                ->set(InMemoryStorage::class)->autowire()
                ->alias(PageStorageInterface::class, InMemoryStorage::class);

            return;
        }

        if ($driver === 'json' || !class_exists(Connection::class)) {
            $container->services()
                ->set(JsonFileStorage::class)
                    ->autowire()
                    ->arg('$storageDir', (string) ($storageConfig['json_dir'] ?? '%kernel.project_dir%/var/page-builder'))
                ->alias(PageStorageInterface::class, JsonFileStorage::class);

            return;
        }

        $connectionName = (string) ($storageConfig['connection'] ?? 'default');
        $connectionService = $connectionName === 'default'
            ? Connection::class
            : 'doctrine.dbal.' . $connectionName . '_connection';

        $container->services()
            ->set(DoctrineDbalStorage::class)
                ->autowire()
                ->args([
                    '$connection' => service($connectionService),
                    '$tablePrefix' => (string) ($storageConfig['table_prefix'] ?? 'liveux_pb_'),
                    '$autoCreateTables' => (bool) ($storageConfig['auto_create_tables'] ?? true),
                ])
            ->alias(PageStorageInterface::class, DoctrineDbalStorage::class);
    }

    private function registerOptionalFileManagerBridge(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('liveux_file_manager') || !interface_exists(AssetUsageCheckerInterface::class)) {
            return;
        }

        $container->services()
            ->set(PageBuilderAssetUsageChecker::class)
                ->autowire()
                ->arg('$urlGenerator', service('router')->nullOnInvalid())
                ->tag('liveux_file_manager.usage_checker');
    }

    /**
     * @param array<string, mixed> $menuBuilderConfig
     */
    private function registerOptionalMenuBuilderBridge(array $menuBuilderConfig, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('liveux_menu_builder') || !interface_exists(MenuSourceInterface::class) || !class_exists(MenuManager::class)) {
            return;
        }

        $allowedMenus = is_array($menuBuilderConfig['allowed_menus'] ?? null)
            ? array_values(array_filter($menuBuilderConfig['allowed_menus'], 'is_string'))
            : [];
        $editorUrlPattern = is_string($menuBuilderConfig['editor_url_pattern'] ?? null)
            ? trim($menuBuilderConfig['editor_url_pattern'])
            : '';
        $menuEditorRole = is_string($menuBuilderConfig['editor_role'] ?? null)
            ? trim($menuBuilderConfig['editor_role'])
            : '';
        $menuEditorRole = $menuEditorRole !== '' ? $menuEditorRole : null;

        $services = $container->services();
        $services->set(PageBuilderMenuSource::class)
            ->autowire()
            ->tag('liveux_menu_builder.source', ['priority' => 10]);

        $services->set(MenuBlock::class)
            ->autowire()
            ->autoconfigure()
            ->arg('$allowedMenus', $allowedMenus)
            ->tag(PageBlockPass::TAG)
            ->tag('kernel.reset', ['method' => 'reset']);

        $services->set(MissingMenuAuditRule::class)
            ->autowire()
            ->autoconfigure()
            ->arg('$allowedMenus', $allowedMenus)
            ->tag('liveux_page_builder.audit_rule', ['priority' => 5])
            ->tag('kernel.reset', ['method' => 'reset']);

        $services->set(MenuCacheInvalidationListener::class)
            ->autowire()
            ->arg('$menuBlock', service(MenuBlock::class)->nullOnInvalid())
            ->arg('$missingMenuAuditRule', service(MissingMenuAuditRule::class)->nullOnInvalid())
            ->arg('$menuManager', service(MenuManager::class)->nullOnInvalid())
            ->tag('kernel.event_listener', ['event' => MenuSavedEvent::class])
            ->tag('kernel.event_listener', ['event' => PagePublishedEvent::class, 'method' => 'onPageChanged'])
            ->tag('kernel.event_listener', ['event' => PageDeletedEvent::class, 'method' => 'onPageChanged']);

        $services->set(MenuBuilderStudioBridge::class)
            ->autowire()
            ->arg('$allowedMenus', $allowedMenus)
            ->arg('$editorUrlPattern', $editorUrlPattern);

        $services->get(PageEditorComponent::class)
            ->arg('$menuBridge', service(MenuBuilderStudioBridge::class))
            ->arg('$menuEditorRole', $menuEditorRole);
    }

    private function prependAssetMapper(ContainerBuilder $builder): void
    {
        if (!$this->isAssetMapperAvailable($builder)) {
            return;
        }

        $assetsPath = $this->getPath() . '/assets';
        if (!is_dir($assetsPath)) {
            return;
        }

        $paths = [];
        foreach (['controllers', 'styles', 'frontend', 'images'] as $subDir) {
            $candidate = $assetsPath . '/' . $subDir;
            if (is_dir($candidate)) {
                $paths[$candidate] = '@liveux/page-builder-bundle/' . $subDir;
            }
        }

        if ($paths !== []) {
            if ($builder->hasExtension('asset_mapper')) {
                $builder->prependExtensionConfig('asset_mapper', [
                    'paths' => $paths,
                ]);
            } else {
                $builder->prependExtensionConfig('framework', [
                    'asset_mapper' => [
                        'paths' => $paths,
                    ],
                ]);
            }
        }
    }

    private function isAssetMapperAvailable(ContainerBuilder $builder): bool
    {
        if (!interface_exists(AssetMapperInterface::class)) {
            return false;
        }

        $hasAssetMapperExt = $builder->hasExtension('asset_mapper');
        $hasFrameworkExt = $builder->hasExtension('framework');
        if (!$hasAssetMapperExt && !$hasFrameworkExt) {
            return false;
        }

        if (!$hasAssetMapperExt && !$this->hasLegacyFrameworkAssetMapper($builder)) {
            return false;
        }

        return $this->isAssetMapperEnabled($builder, $hasFrameworkExt, $hasAssetMapperExt);
    }

    private function hasLegacyFrameworkAssetMapper(ContainerBuilder $builder): bool
    {
        if (!$builder->hasParameter('kernel.bundles_metadata')) {
            return false;
        }
        $bundlesMetadata = $builder->getParameter('kernel.bundles_metadata');
        if (!is_array($bundlesMetadata) || !isset($bundlesMetadata['FrameworkBundle']['path'])) {
            return false;
        }

        return is_string($bundlesMetadata['FrameworkBundle']['path'])
            && is_file($bundlesMetadata['FrameworkBundle']['path'] . '/Resources/config/asset_mapper.php');
    }

    private function isAssetMapperEnabled(ContainerBuilder $builder, bool $hasFrameworkExt, bool $hasAssetMapperExt): bool
    {
        $frameworkEnabled = null;
        if ($hasFrameworkExt) {
            foreach ($builder->getExtensionConfig('framework') as $config) {
                if (!is_array($config)) {
                    continue;
                }
                foreach (['asset_mapper', 'asset-mapper'] as $key) {
                    if (array_key_exists($key, $config)) {
                        $frameworkEnabled = $this->extractEnabledFlag($config[$key], $frameworkEnabled);
                    }
                }
            }
        }

        $assetMapperEnabled = null;
        if ($hasAssetMapperExt) {
            foreach ($builder->getExtensionConfig('asset_mapper') as $config) {
                $assetMapperEnabled = $this->extractEnabledFlag($config, $assetMapperEnabled);
            }
        }

        if ($frameworkEnabled === null && $assetMapperEnabled === null) {
            return true;
        }
        if ($frameworkEnabled === null) {
            return $assetMapperEnabled;
        }
        if ($assetMapperEnabled === null) {
            return $frameworkEnabled;
        }

        return $frameworkEnabled || $assetMapperEnabled;
    }

    private function extractEnabledFlag(mixed $config, ?bool $current): ?bool
    {
        if (is_bool($config)) {
            return $config;
        }
        if ($config === null) {
            return true;
        }
        if (is_array($config) && array_key_exists('enabled', $config)) {
            return (bool) $config['enabled'];
        }

        return $current;
    }

    private function prependTwig(ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('twig')) {
            return;
        }

        $templatesPath = $this->getPath() . '/templates';
        if (!is_dir($templatesPath)) {
            return;
        }

        $paths = [];
        if ($builder->hasParameter('kernel.project_dir')) {
            $projectDir = (string) $builder->getParameter('kernel.project_dir');
            foreach (['LiveUXPageBuilderBundle', 'PageBuilderBundle'] as $overrideDirName) {
                $overridePath = $projectDir . '/templates/bundles/' . $overrideDirName;
                if (is_dir($overridePath)) {
                    $paths[$overridePath] = 'LiveUXPageBuilder';
                }
            }
        }
        $paths[$templatesPath] = 'LiveUXPageBuilder';

        $builder->prependExtensionConfig('twig', [
            'paths' => $paths,
        ]);
    }
}
