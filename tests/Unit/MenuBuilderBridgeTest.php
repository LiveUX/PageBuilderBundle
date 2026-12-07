<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\MenuBuilderBundle\Contract\MenuSourceInterface;
use LiveUX\MenuBuilderBundle\Event\MenuSavedEvent;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Security\MenuSecurityChecker;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Storage\InMemoryMenuStorage;
use LiveUX\MenuBuilderBundle\Tree\TreeSerializer;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\MenuBuilderBundle\Url\ChainUrlResolver;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBlock;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBuilderStudioBridge;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuCacheInvalidationListener;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MissingMenuAuditRule;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\PageBuilderMenuSource;
use LiveUX\PageBuilderBundle\Contract\PreviewUrlResolverInterface;
use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

final class MenuBuilderBridgeTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(MenuSourceInterface::class)) {
            self::markTestSkipped('liveux/menu-builder-bundle is not installed.');
        }
    }

    public function testPageBuilderMenuSourceSearchesAndBatchResolvesPublishedPagesOnly(): void
    {
        $pageManager = $this->createPageManager();

        $publishedKey = new PageKey('summer-campaign', 'en', 'default', 'web');
        $pageManager->publish($publishedKey, 'admin', 'initial', [], null, ['title' => 'Summer Campaign 2026']);

        $fallbackTitleKey = new PageKey('about-us', 'en', 'default', 'web');
        $pageManager->publish($fallbackTitleKey, 'admin', 'initial', []);

        $draftOnlyKey = new PageKey('draft-landing', 'en', 'default', 'web');
        $pageManager->saveDraft($draftOnlyKey, [], null, 'admin', ['title' => 'Secret Draft']);

        $internalKey = PageKey::sections('en', 'default', 'web');
        $pageManager->publish($internalKey, 'admin', 'internal', []);

        $source = new PageBuilderMenuSource($pageManager, $this->createUrlResolver());

        self::assertSame('page_builder_page', $source->getKey());
        self::assertTrue($source->isSearchable());

        $all = $source->search('', 1, 20);
        self::assertSame(2, $all->total);
        self::assertCount(2, $all->items);
        self::assertSame('About Us', $all->items[0]->label);
        self::assertSame('/page/about-us', $all->items[0]->url);
        self::assertSame('Summer Campaign 2026', $all->items[1]->label);
        self::assertSame('/page/summer-campaign', $all->items[1]->url);

        $filtered = $source->search('summer', 1, 20);
        self::assertSame(1, $filtered->total);
        self::assertSame($publishedKey->toString(), $filtered->items[0]->entityId);

        self::assertNull($source->resolveItem($draftOnlyKey->toString()));
        self::assertNull($source->resolveItem($internalKey->toString()));
        self::assertNull($source->resolveItem(''));
        self::assertNull($source->resolveItem('---'));

        $batch = $source->resolveItems([
            $publishedKey->toString(),
            $draftOnlyKey->toString(),
            $fallbackTitleKey->toString(),
            $publishedKey->toString(),
        ]);
        self::assertCount(2, $batch);
        self::assertArrayHasKey($publishedKey->toString(), $batch);
        self::assertArrayHasKey($fallbackTitleKey->toString(), $batch);
    }

    public function testMenuBlockRespectsAllowlistDepthAndEditorPlaceholder(): void
    {
        $menuStorage = new InMemoryMenuStorage();
        $menuManager = $this->createMenuManager($menuStorage);

        $deepChild = new MenuItemNode(id: 'n3', type: 'custom', label: 'Level 3', url: '/l3');
        $child = new MenuItemNode(id: 'n2', type: 'custom', label: 'Level 2', url: 'javascript:alert(1)', children: [$deepChild]);
        $root = new MenuItemNode(id: 'n1', type: 'custom', label: 'Level 1', url: '/l1', children: [$child]);

        $menuStorage->save(new MenuDefinition(code: 'footer', name: 'Footer Links', items: [$root]));
        $menuStorage->save(new MenuDefinition(code: 'admin_internal', name: 'Admin Internal', items: [$root]));

        $block = new MenuBlock($menuManager, $menuStorage, ['footer']);
        $schemaField = null;
        foreach ($block->getSchema()->getFields() as $field) {
            if ($field->name === 'menuCode') {
                $schemaField = $field;
                break;
            }
        }
        self::assertNotNull($schemaField);
        $choices = $schemaField->options['choices'] ?? [];
        self::assertContains('footer', $choices);
        self::assertNotContains('admin_internal', $choices);
        self::assertArrayHasKey('Footer Links (footer)', $choices);
        self::assertSame('footer', $choices['Footer Links (footer)']);

        $pageKey = new PageKey('home', 'en', 'default', 'web');

        // Allowed menu pruned to maxDepth = 2
        $allowedInstance = new BlockInstance('b1', MenuBlock::BLOCK_TYPE, 1, true, [
            'menuCode' => 'footer',
            'layout' => 'pills',
            'maxDepth' => 2,
        ]);
        $storefrontCtx = new BlockContext($allowedInstance, $pageKey, isEditor: false);
        $resolved = $block->resolve($storefrontCtx);
        self::assertTrue($block->shouldRender($storefrontCtx, $resolved));
        self::assertCount(1, $resolved['items']);
        self::assertCount(1, $resolved['items'][0]->children);
        self::assertSame('#', $resolved['items'][0]->children[0]->url);
        self::assertSame([], $resolved['items'][0]->children[0]->children);

        // Disallowed menu blocked on storefront, visible placeholder in editor
        $blockedInstance = new BlockInstance('b2', MenuBlock::BLOCK_TYPE, 1, true, [
            'menuCode' => 'admin_internal',
        ]);
        $blockedStorefront = new BlockContext($blockedInstance, $pageKey, isEditor: false);
        $blockedData = $block->resolve($blockedStorefront);
        self::assertSame([], $blockedData['items']);
        self::assertFalse($block->shouldRender($blockedStorefront, $blockedData));

        $blockedEditor = new BlockContext($blockedInstance, $pageKey, isEditor: true);
        self::assertTrue($block->shouldRender($blockedEditor, $blockedData));
    }

    public function testMissingMenuAuditRuleDetectsAllStatesIncludingNestedSlots(): void
    {
        $menuStorage = new InMemoryMenuStorage();
        $menuStorage->save(new MenuDefinition(
            code: 'valid_menu',
            name: 'Valid',
            items: [new MenuItemNode(id: 'i1', type: 'custom', label: 'Home', url: '/')],
        ));
        $menuStorage->save(new MenuDefinition(code: 'empty_menu', name: 'Empty', items: []));

        $rule = new MissingMenuAuditRule($menuStorage, ['valid_menu', 'empty_menu', 'ghost_menu']);
        $pageKey = new PageKey('home', 'en', 'default', 'web');

        $blocks = [
            new BlockInstance('b_ok', MenuBlock::BLOCK_TYPE, 1, true, ['menuCode' => 'valid_menu']),
            new BlockInstance('b_none', MenuBlock::BLOCK_TYPE, 1, true, ['menuCode' => '']),
            new BlockInstance('b_disallowed', MenuBlock::BLOCK_TYPE, 1, true, ['menuCode' => 'secret_menu']),
            new BlockInstance('b_cols', 'core.columns', 1, true, [], [
                'col_1' => [
                    new BlockInstance('b_missing', MenuBlock::BLOCK_TYPE, 1, true, ['menuCode' => 'ghost_menu']),
                    new BlockInstance('b_empty', MenuBlock::BLOCK_TYPE, 1, true, ['menuCode' => 'empty_menu']),
                ],
            ]),
        ];

        $issues = $rule->audit($pageKey, $blocks);
        $codes = array_map(static fn (AuditIssue $i): string => $i->code, $issues);

        self::assertSame(['menu_not_selected', 'menu_not_allowed', 'missing_menu', 'empty_menu'], $codes);
    }

    public function testMenuCacheInvalidationListenerInvalidatesMenuTags(): void
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $item = $pool->getItem('cached_footer_fragment');
        $item->set('html');
        $item->tag(['menu_footer']);
        $pool->save($item);
        self::assertTrue($pool->hasItem('cached_footer_fragment'));

        $listener = new MenuCacheInvalidationListener(new PageBuilderCacheInvalidator($pool));
        $listener(new MenuSavedEvent(new MenuDefinition(code: 'footer', name: 'Footer', items: [])));

        self::assertFalse($pool->hasItem('cached_footer_fragment'));
    }

    public function testMenuBuilderStudioBridgeCreatesUniqueSlugsAndResolvesEditorUrl(): void
    {
        $storage = new InMemoryMenuStorage();
        $manager = $this->createMenuManager($storage);
        $bridge = new MenuBuilderStudioBridge($manager, $storage, [], '/panel/menuler/builder/{code}');

        $first = $bridge->createMenu('Alt Bilgi Menüsü', 'tr');
        self::assertSame('alt-bilgi-menusu', $first->code);
        self::assertSame('Alt Bilgi Menüsü', $first->name);
        self::assertSame('tr', $first->locale);

        $second = $bridge->createMenu('Alt Bilgi Menüsü', 'tr');
        self::assertSame('alt-bilgi-menusu-2', $second->code);

        self::assertSame('/panel/menuler/builder/alt-bilgi-menusu', $bridge->getEditorUrl('alt-bilgi-menusu'));
        self::assertNull($bridge->getEditorUrl('../bad'));

        $restricted = new MenuBuilderStudioBridge($manager, $storage, ['footer'], 'javascript:alert(1)');
        self::assertFalse($restricted->isAllowed('main'));
        self::assertNull($restricted->getEditorUrl('footer'));
    }

    public function testPageEditorComponentEnforcesMenuEditorRole(): void
    {
        $menuStorage = new InMemoryMenuStorage();
        $menuManager = $this->createMenuManager($menuStorage);
        $bridge = new MenuBuilderStudioBridge($menuManager, $menuStorage, [], '/panel/menuler/builder/{code}');
        $bridge->createMenu('Main', 'tr');

        $registry = new \LiveUX\PageBuilderBundle\Registry\BlockRegistry(
            new \Symfony\Component\DependencyInjection\ServiceLocator([]),
            [],
        );
        $loader = new \Twig\Loader\FilesystemLoader([dirname(__DIR__, 2) . '/templates']);
        $loader->addPath(dirname(__DIR__, 2) . '/templates', 'LiveUXPageBuilder');
        $twig = new \Twig\Environment($loader);
        $renderer = new \LiveUX\PageBuilderBundle\Renderer\PageRenderer(
            $registry,
            new \LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver($twig),
            $twig,
        );

        $deniedAuth = $this->createStub(\Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface::class);
        $deniedAuth->method('isGranted')->willReturnCallback(
            static fn (mixed $attr): bool => $attr !== 'ROLE_MENU_BUILDER_EDIT',
        );

        $editor = new \LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent(
            $this->createPageManager(),
            $registry,
            $renderer,
            new \LiveUX\PageBuilderBundle\Auditor\PageAuditor([]),
            authChecker: $deniedAuth,
            menuBridge: $bridge,
            menuEditorRole: 'ROLE_MENU_BUILDER_EDIT',
        );
        $editor->mount('home');

        self::assertFalse($editor->canEditMenus());
        self::assertFalse($editor->canCreateMenus());

        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);
        $editor->openMenuEditor('main');
    }

    private function createPageManager(): PageManager
    {
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };

        return new PageManager(new InMemoryStorage(), $dispatcher);
    }

    private function createUrlResolver(): PreviewUrlResolverInterface
    {
        return new class implements PreviewUrlResolverInterface {
            public function resolvePageUrl(PageKey $key): ?string
            {
                return '/page/' . $key->code;
            }
        };
    }

    private function createMenuManager(InMemoryMenuStorage $storage): MenuManager
    {
        return new MenuManager(
            storage: $storage,
            validator: new TreeValidator(),
            serializer: new TreeSerializer(),
            urlResolver: new ChainUrlResolver([]),
            securityChecker: new MenuSecurityChecker(),
        );
    }
}
