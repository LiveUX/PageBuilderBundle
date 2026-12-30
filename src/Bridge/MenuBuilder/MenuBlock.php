<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Bridge\MenuBuilder;

use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Model\MenuItemNode;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\MenuBuilderBundle\Tree\TreeValidator;
use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Service\UiTranslator;
use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Optional navigation menu block auto-registered when liveux/menu-builder-bundle is installed.
 * Intentionally NOT CacheableBlockInterface because menu output varies by active route and user roles.
 */
#[AsPageBlock(
    type: 'core.navigation',
    label: 'Navigation Menu',
    group: 'Layout',
    description: 'Renders a LiveUX MenuBuilder menu (horizontal bar, vertical list, pills, or footer columns).',
    icon: 'menu',
    priority: 68,
    allowInSlots: true,
)]
final class MenuBlock extends AbstractPageBlock implements ResetInterface
{
    public const string BLOCK_TYPE = 'core.navigation';

    private const array VALID_LAYOUTS = [
        'horizontal',
        'vertical',
        'pills',
        'footer_columns',
    ];

    /** @var list<string> */
    private readonly array $allowedMenus;

    /** @var array<string, string>|null */
    private ?array $cachedMenuChoices = null;

    /**
     * @param list<string> $allowedMenus When non-empty, restricts Studio choices and rendering to these menu codes.
     */
    public function __construct(
        private readonly MenuManager $menuManager,
        private readonly MenuStorageInterface $menuStorage,
        array $allowedMenus = [],
        private readonly ?UiTranslator $ui = null,
        private readonly LinkValidator $linkValidator = new LinkValidator(),
        private readonly ?RequestStack $requestStack = null,
    ) {
        $this->allowedMenus = array_values(array_unique(array_filter(
            array_map(static fn (mixed $code): string => is_string($code) ? trim($code) : '', $allowedMenus),
            static fn (string $code): bool => $code !== '',
        )));
    }

    public function reset(): void
    {
        $this->cachedMenuChoices = null;
    }

    public function getDefaultData(): array
    {
        return [
            'menuCode' => '',
            'title' => '',
            'layout' => 'horizontal',
            'maxDepth' => 2,
            'showBadges' => true,
        ];
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addField(
                'menuCode',
                FieldType::SELECT,
                $this->t('page_builder.nav.menu', 'Menu'),
                '',
                false,
                'content',
                '',
                ['choices' => $this->buildMenuChoices(), 'allowUnlisted' => true],
            )
            ->addText('title', $this->t('page_builder.nav.heading', 'Heading (optional)'), '')
            ->addSelect('layout', $this->t('page_builder.nav.layout', 'Layout'), $this->buildLayoutChoices(), 'horizontal', 'style')
            ->addNumber('maxDepth', $this->t('page_builder.nav.max_depth', 'Max Depth'), 2, 1, 4)
            ->addToggle('showBadges', $this->t('page_builder.nav.show_badges', 'Show Item Badges'), true, 'style');
    }

    public function resolve(BlockContext $context): array
    {
        $raw = array_merge($this->getDefaultData(), $context->block->data);
        $menuCode = is_string($raw['menuCode'] ?? null) ? trim($raw['menuCode']) : '';
        $title = is_string($raw['title'] ?? null) ? mb_substr(trim($raw['title']), 0, 160) : '';
        $rawMaxDepth = $raw['maxDepth'] ?? null;
        if (is_int($rawMaxDepth)) {
            $maxDepth = max(1, min(4, $rawMaxDepth));
        } elseif (is_numeric($rawMaxDepth) && is_finite((float) $rawMaxDepth)) {
            $f = (float) $rawMaxDepth;
            $maxDepth = max(1, min(4, $f >= (float) PHP_INT_MAX ? 4 : ($f <= (float) PHP_INT_MIN ? 1 : (int) $f)));
        } else {
            $maxDepth = 2;
        }
        $layout = is_string($raw['layout'] ?? null) && in_array($raw['layout'], self::VALID_LAYOUTS, true)
            ? $raw['layout']
            : 'horizontal';
        $showBadges = in_array($raw['showBadges'] ?? true, [true, 1, '1', 'true'], true);

        $locale = MenuBuilderStudioBridge::normalizeMenuLocale($context->pageKey->locale);
        $items = [];
        $menuAllowed = $menuCode !== ''
            && MenuBuilderStudioBridge::isValidMenuCode($menuCode, 120)
            && $this->isMenuAllowed($menuCode);
        if ($menuAllowed) {
            if (!$context->isEditor && $this->menuHasUserTargetedRules($menuCode, $locale)) {
                $this->markPrivateResponse();
            }
            try {
                $rawItems = $this->menuManager->getRenderableItems($menuCode, $locale);
            } catch (\Throwable) {
                $rawItems = [];
            }
            $items = $this->pruneAndSanitizeNodes($rawItems, $maxDepth);
        }

        return [
            'menuCode' => $menuCode,
            'title' => $title,
            'layout' => $layout,
            'maxDepth' => $maxDepth,
            'showBadges' => $showBadges,
            'items' => $items,
            'menuAllowed' => $menuAllowed,
        ];
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        if ($context->isEditor) {
            return true;
        }

        return is_array($resolvedData['items'] ?? null) && $resolvedData['items'] !== [];
    }

    public function getSettingsTemplate(): ?string
    {
        return '@LiveUXPageBuilder/blocks/settings/navigation_helper.html.twig';
    }

    private function t(string $key, string $default): string
    {
        return $this->ui !== null ? $this->ui->trans($key, $default) : $default;
    }

    private function isMenuAllowed(string $menuCode): bool
    {
        if ($this->allowedMenus === []) {
            return true;
        }

        return in_array($menuCode, $this->allowedMenus, true);
    }

    /**
     * BlockSchema::addSelect() expects label => value pairs.
     *
     * @return array<string, string>
     */
    private function buildLayoutChoices(): array
    {
        return [
            $this->t('page_builder.nav.layout_horizontal', 'Horizontal Bar') => 'horizontal',
            $this->t('page_builder.nav.layout_vertical', 'Vertical List') => 'vertical',
            $this->t('page_builder.nav.layout_pills', 'Pills') => 'pills',
            $this->t('page_builder.nav.layout_footer_columns', 'Footer Columns') => 'footer_columns',
        ];
    }

    /**
     * BlockSchema::addSelect() expects label => value pairs.
     *
     * @return array<string, string>
     */
    private function buildMenuChoices(): array
    {
        if ($this->cachedMenuChoices !== null) {
            return $this->cachedMenuChoices;
        }

        $choices = [$this->t('page_builder.nav.select_menu', '— Select menu —') => ''];
        $seenCodes = [];

        try {
            $menus = $this->menuStorage->findAll();
        } catch (\Throwable) {
            $menus = [];
        }

        foreach ($menus as $menu) {
            if (!$this->isMenuAllowed($menu->code) || isset($seenCodes[$menu->code])) {
                continue;
            }
            $seenCodes[$menu->code] = true;
            $choices[sprintf('%s (%s)', $menu->name, $menu->code)] = $menu->code;
        }

        foreach ($this->allowedMenus as $allowedCode) {
            if (!isset($seenCodes[$allowedCode])) {
                $seenCodes[$allowedCode] = true;
                $choices[$allowedCode] = $allowedCode;
            }
        }

        return $this->cachedMenuChoices = $choices;
    }

    /**
     * @param list<MenuItemNode> $nodes
     *
     * @return list<MenuItemNode>
     */
    private function pruneAndSanitizeNodes(array $nodes, int $maxDepth, int $currentDepth = 1): array
    {
        $result = [];
        foreach ($nodes as $node) {
            $safeUrl = $this->sanitizeMenuNodeUrl($node->url);
            $children = $currentDepth < $maxDepth && $node->children !== []
                ? $this->pruneAndSanitizeNodes($node->children, $maxDepth, $currentDepth + 1)
                : [];
            $result[] = $node->withResolvedUrl($safeUrl)->withChildren($children);
        }

        return $result;
    }

    private function sanitizeMenuNodeUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return '';
        }

        $sanitized = $this->linkValidator->sanitize($trimmed);
        if ($sanitized !== '') {
            return $sanitized;
        }

        if (
            class_exists(TreeValidator::class)
            && preg_match('/[\x00-\x1F\x7F<>"\'`\\\\]/', $trimmed) !== 1
            && TreeValidator::isSafeUrl($trimmed)
        ) {
            return $trimmed;
        }

        return '';
    }

    private function menuHasUserTargetedRules(string $menuCode, ?string $locale): bool
    {
        try {
            $menu = $this->findEffectivePublishedMenu($menuCode, $locale);
        } catch (\Throwable) {
            return false;
        }

        return $menu !== null && $this->nodesHaveUserTargeting($menu->items);
    }

    private function findEffectivePublishedMenu(string $menuCode, ?string $locale): ?MenuDefinition
    {
        $found = $this->menuStorage->find($menuCode, $locale);
        if ($found !== null && ($found->metadata['neverPublished'] ?? false) === true) {
            $found = null;
        }
        if ($found === null && $locale !== null) {
            $fallback = $this->menuStorage->find($menuCode, null);
            if ($fallback !== null && ($fallback->metadata['neverPublished'] ?? false) !== true) {
                $found = $fallback;
            }
        }

        return $found;
    }

    /**
     * @param list<MenuItemNode> $nodes
     */
    private function nodesHaveUserTargeting(array $nodes, int $depth = 0): bool
    {
        if ($depth > 6) {
            return false;
        }
        foreach ($nodes as $node) {
            if ($node->roles !== [] || (is_string($node->visibilityExpression) && trim($node->visibilityExpression) !== '')) {
                return true;
            }
            if ($node->children !== [] && $this->nodesHaveUserTargeting($node->children, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    private function markPrivateResponse(): void
    {
        $this->requestStack?->getCurrentRequest()?->attributes->set(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR, true);
        $this->requestStack?->getMainRequest()?->attributes->set(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR, true);
    }
}
