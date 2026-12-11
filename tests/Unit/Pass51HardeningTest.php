<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class Pass51HardeningTest extends TestCase
{
    public function testHierarchySorterBoundsOversizedParentId(): void
    {
        $component = new HierarchySorterComponent(
            new HierarchyProviderRegistry(new ServiceLocator([]), []),
            new EventDispatcher(),
        );

        $component->parentId = str_repeat('x', 500);
        $component->guardReRender();
        self::assertSame(128, mb_strlen((string) $component->parentId));

        $component->drillInto(str_repeat('y', 300));
        self::assertSame(128, mb_strlen((string) $component->parentId));

        $component->goToParent('   ');
        self::assertNull($component->parentId);
    }
}
