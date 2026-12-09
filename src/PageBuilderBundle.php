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
    public const string VERSION = '0.1.1';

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

        $cachePool = is_string($config['cache_pool'] ?? null) && trim($config['cache_pool']) !== ''
            ? trim($config['cache_pool'])
            : 'cache.app';
        $container->services()
            ->get(PageRenderer::class)
            ->arg('$cache', service($cachePool)->nullOnInvalid());
        if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
            $container->services()
                ->get(DoctorCommand::class)
                ->arg('$cache', service($cachePool)->nullOnInvalid());
        }
        $container->services()
            ->get(PageBuilderCacheInvalidator::class)
            ->arg('$cache', service($cachePool)->nullOnInvalid());

        $formLimiterId = is_string($config['rate_limiters']['form'] ?? null) ? trim($config['rate_limiters']['form']) : '';
        $trackLimiterId = is_string($config['rate_limiters']['track'] ?? null) ? trim($config['rate_limiters']['track']) : '';
        $publicCtrlDef = $container->services()->get(PublicInteractionController::class);
        if ($formLimiterId !== '') {
            $publicCtrlDef->arg('$formLimiter', service($formLimiterId)->nullOnInvalid());
        }
        if ($trackLimiterId !== '') {
            $publicCtrlDef->arg('$trackLimiter', service($trackLimiterId)->nullOnInvalid());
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
        $this->registerOptionalFileManagerBridge($container);
        $this->registerOptionalMenuBuilderBridge($config['menu_builder'] ?? [], $container);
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

    private function registerOptionalFileManagerBridge(ContainerConfigurator $container): void
    {
        if (!interface_exists(AssetUsageCheckerInterface::class)) {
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
    private function registerOptionalMenuBuilderBridge(array $menuBuilderConfig, ContainerConfigurator $container): void
    {
        if (!interface_exists(MenuSourceInterface::class) || !class_exists(MenuManager::class)) {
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
            ->arg('$allowedMenus', $allowedMenus)
            ->tag(PageBlockPass::TAG);

        $services->set(MissingMenuAuditRule::class)
            ->autowire()
            ->arg('$allowedMenus', $allowedMenus)
            ->tag('liveux_page_builder.audit_rule', ['priority' => 5]);

        $services->set(MenuCacheInvalidationListener::class)
            ->autowire()
            ->tag('kernel.event_listener', ['event' => MenuSavedEvent::class]);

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
        if (!$builder->hasExtension('framework') || !interface_exists(AssetMapperInterface::class)) {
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
            $builder->prependExtensionConfig('framework', [
                'asset_mapper' => [
                    'paths' => $paths,
                ],
            ]);
        }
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
