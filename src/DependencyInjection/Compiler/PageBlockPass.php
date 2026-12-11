<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\DependencyInjection\Compiler;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Contract\BlockInterface;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LogicException;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class PageBlockPass implements CompilerPassInterface
{
    public const string TAG = 'liveux_page_builder.block';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(BlockRegistry::class)) {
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
            if (!$ref->implementsInterface(BlockInterface::class)) {
                throw new LogicException(sprintf('Service "%s" (%s) tagged with #[AsPageBlock] must implement %s.', $serviceId, $class, BlockInterface::class));
            }
            $attrs = $ref->getAttributes(AsPageBlock::class);
            if ($attrs === []) {
                continue;
            }

            /** @var AsPageBlock $attr */
            $attr = $attrs[0]->newInstance();
            if ($attr->type === '' || preg_match('/^[a-z0-9_]+(?:\.[a-z0-9_-]+)*$/', $attr->type) !== 1) {
                throw new LogicException(sprintf('Invalid #[AsPageBlock] type "%s" on "%s".', $attr->type, $class));
            }
            if (isset($serviceMap[$attr->type])) {
                throw new LogicException(sprintf('Duplicate #[AsPageBlock] type "%s" registered by "%s".', $attr->type, $class));
            }
            $serviceMap[$attr->type] = new Reference($serviceId);
            $metadataMap[$attr->type] = [
                'type' => $attr->type,
                'label' => $attr->label,
                'group' => $attr->group,
                'description' => $attr->description,
                'icon' => $attr->icon,
                'priority' => $attr->priority,
                'schemaVersion' => $attr->schemaVersion,
                'allowInSlots' => $attr->allowInSlots,
            ];
        }

        $registryDef = $container->getDefinition(BlockRegistry::class);
        $registryDef->setArgument('$locator', ServiceLocatorTagPass::register($container, $serviceMap));
        $registryDef->setArgument('$metadataMap', $metadataMap);
    }
}
