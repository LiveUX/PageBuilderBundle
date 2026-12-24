<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Bridge\MenuBuilder;

use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\PageAuditRuleInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Service\UiTranslator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Audits core.navigation blocks for unselected, disallowed, missing, or empty MenuBuilder menus.
 */
final class MissingMenuAuditRule implements PageAuditRuleInterface, ResetInterface
{
    /** @var list<string> */
    private readonly array $allowedMenus;

    /** @var array<string, ?MenuDefinition> */
    private array $menuCache = [];

    /**
     * @param list<string> $allowedMenus
     */
    public function __construct(
        private readonly MenuStorageInterface $menuStorage,
        array $allowedMenus = [],
        private readonly ?UiTranslator $ui = null,
        private readonly ?BlockRegistry $blockRegistry = null,
    ) {
        $this->allowedMenus = array_values(array_unique(array_filter(
            array_map(static fn (mixed $code): string => is_string($code) ? trim($code) : '', $allowedMenus),
            static fn (string $code): bool => $code !== '',
        )));
    }

    public function reset(): void
    {
        $this->menuCache = [];
    }

    public function audit(PageKey $pageKey, array $blocks): array
    {
        $issues = [];
        $locale = $pageKey->locale !== 'default' ? $pageKey->locale : null;
        $this->inspectBlocks($locale, $blocks, $issues);

        return $issues;
    }

    /**
     * @param list<BlockInstance> $blocks
     * @param list<AuditIssue>    $issues
     */
    private function inspectBlocks(?string $locale, array $blocks, array &$issues, int $depth = 0): void
    {
        if ($depth > 6) {
            return;
        }

        foreach ($blocks as $block) {
            if (!$block->active) {
                continue;
            }
            if ($block->type === MenuBlock::BLOCK_TYPE) {
                $issue = $this->auditMenuBlock($locale, $block);
                if ($issue !== null) {
                    $issues[] = $issue;
                }
            }

            $definedSlots = $this->resolveDefinedSlots($block);
            foreach ($block->slots as $slotName => $children) {
                if ($definedSlots !== null && !in_array($slotName, $definedSlots, true)) {
                    continue;
                }
                $this->inspectBlocks($locale, $children, $issues, $depth + 1);
            }
        }
    }

    /**
     * @return list<string>|null
     */
    private function resolveDefinedSlots(BlockInstance $block): ?array
    {
        if ($this->blockRegistry === null || !$this->blockRegistry->has($block->type)) {
            return null;
        }
        $handler = $this->blockRegistry->get($block->type);
        if (!$handler instanceof SlotContainerInterface) {
            return null;
        }
        $effectiveBlock = $block;
        if ($handler instanceof BlockUpgraderInterface) {
            $meta = $this->blockRegistry->getMetadata($block->type);
            if ($meta !== null && $block->schemaVersion < $meta->schemaVersion) {
                $effectiveBlock = $block->withUpgradedData($handler->upgrade($block->data, $block->schemaVersion), $meta->schemaVersion);
            }
        }

        return array_keys($handler->getSlotDefinitions($effectiveBlock));
    }

    private function auditMenuBlock(?string $locale, BlockInstance $block): ?AuditIssue
    {
        $menuCode = is_string($block->data['menuCode'] ?? null) ? trim($block->data['menuCode']) : '';
        if ($menuCode === '') {
            return new AuditIssue(
                severity: AuditIssue::SEVERITY_WARNING,
                code: 'menu_not_selected',
                message: $this->t('page_builder.nav.audit_not_selected', 'Navigation Menu block has no menu selected.'),
                blockId: $block->id,
            );
        }

        if ($this->allowedMenus !== [] && !in_array($menuCode, $this->allowedMenus, true)) {
            return new AuditIssue(
                severity: AuditIssue::SEVERITY_ERROR,
                code: 'menu_not_allowed',
                message: $this->t(
                    'page_builder.nav.audit_not_allowed',
                    'Menu "%code%" is not in liveux_page_builder.menu_builder.allowed_menus.',
                    ['%code%' => $menuCode],
                ),
                blockId: $block->id,
                meta: ['menuCode' => $menuCode],
            );
        }

        $menu = $this->resolveMenu($menuCode, $locale);
        if ($menu === null) {
            return new AuditIssue(
                severity: AuditIssue::SEVERITY_ERROR,
                code: 'missing_menu',
                message: $this->t(
                    'page_builder.nav.audit_missing',
                    'Referenced MenuBuilder menu "%code%" does not exist.',
                    ['%code%' => $menuCode],
                ),
                blockId: $block->id,
                meta: ['menuCode' => $menuCode],
            );
        }

        if ($menu->items === []) {
            return new AuditIssue(
                severity: AuditIssue::SEVERITY_WARNING,
                code: 'empty_menu',
                message: $this->t(
                    'page_builder.nav.audit_empty',
                    'Referenced MenuBuilder menu "%code%" has no items.',
                    ['%code%' => $menuCode],
                ),
                blockId: $block->id,
                meta: ['menuCode' => $menuCode],
            );
        }

        return null;
    }

    private function resolveMenu(string $menuCode, ?string $locale): ?MenuDefinition
    {
        $cacheKey = $menuCode . "\0" . ($locale ?? '');
        if (array_key_exists($cacheKey, $this->menuCache)) {
            return $this->menuCache[$cacheKey];
        }

        try {
            $found = $this->menuStorage->find($menuCode, $locale);
            if ($found === null && $locale !== null) {
                $found = $this->menuStorage->find($menuCode, null);
            }
        } catch (\Throwable) {
            return null;
        }

        return $this->menuCache[$cacheKey] = $found;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function t(string $key, string $default, array $params = []): string
    {
        if ($this->ui !== null) {
            return $this->ui->trans($key, $default, $params);
        }

        $replacements = [];
        foreach ($params as $name => $value) {
            $replacements[$name] = is_scalar($value) ? (string) $value : '';
        }

        return strtr($default, $replacements);
    }
}
