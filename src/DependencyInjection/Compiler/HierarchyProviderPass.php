<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\DependencyInjection\Compiler;

use LiveUX\PageBuilderBundle\Attribute\AsHierarchyProvider;
use LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class HierarchyProviderPass implements CompilerPassInterface
{
    public const string TAG = 'liveux_page_builder.hierarchy_provider';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(HierarchyProviderRegistry::class)) {
            return;
        }

        $serviceMap = [];
        $metadataMap = [];

        foreach ($container->findTaggedServiceIds(self::TAG) as $serviceId => $tags) {
            $definition = $container->getDefinition($serviceId);
            if ($definition->isAbstract()) {
                continue;
            }
            $class = $container->getParameterBag()->resolveValue($definition->getClass() ?? $serviceId);
            if (!is_string($class) || !class_exists($class)) {
                continue;
            }

            $ref = new ReflectionClass($class);
            if ($ref->isAbstract()) {
                continue;
            }
            if (!$ref->implementsInterface(HierarchyProviderInterface::class)) {
                throw new \LogicException(sprintf('Service "%s" (%s) tagged as PageBuilder hierarchy provider must implement %s.', $serviceId, $class, HierarchyProviderInterface::class));
            }
            $attrs = $ref->getAttributes(AsHierarchyProvider::class);
            if ($attrs === []) {
                continue;
            }

            /** @var AsHierarchyProvider $attr */
            $attr = $attrs[0]->newInstance();
            if (preg_match('/^[a-zA-Z0-9._-]+$/', $attr->alias) !== 1) {
                throw new \LogicException(sprintf('Invalid PageBuilder hierarchy provider alias "%s" on "%s".', $attr->alias, $class));
            }
            if (isset($serviceMap[$attr->alias])) {
                throw new \LogicException(sprintf('Duplicate PageBuilder hierarchy provider alias "%s" on "%s".', $attr->alias, $class));
            }
            $serviceMap[$attr->alias] = new Reference($serviceId);
            $metadataMap[$attr->alias] = [
                'alias' => $attr->alias,
                'label' => $attr->label !== '' ? $attr->label : ucfirst($attr->alias),
                'supportsReparenting' => $attr->supportsReparenting,
                'supportsCoverEdit' => $attr->supportsCoverEdit,
            ];
        }

        $registryDef = $container->getDefinition(HierarchyProviderRegistry::class);
        $registryDef->setArgument('$locator', ServiceLocatorTagPass::register($container, $serviceMap));
        $registryDef->setArgument('$metadataMap', $metadataMap);
    }
}
