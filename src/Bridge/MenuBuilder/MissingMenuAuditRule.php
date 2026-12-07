<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Bridge\MenuBuilder;

use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\PageBuilderBundle\Contract\PageAuditRuleInterface;
use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Service\UiTranslator;

/**
 * Audits core.navigation blocks for unselected, disallowed, missing, or empty MenuBuilder menus.
 */
final class MissingMenuAuditRule implements PageAuditRuleInterface
{
    /** @var list<string> */
    private readonly array $allowedMenus;

    /**
     * @param list<string> $allowedMenus
     */
    public function __construct(
        private readonly MenuStorageInterface $menuStorage,
        array $allowedMenus = [],
        private readonly ?UiTranslator $ui = null,
    ) {
        $this->allowedMenus = array_values(array_unique(array_filter(
            array_map(static fn (mixed $code): string => is_string($code) ? trim($code) : '', $allowedMenus),
            static fn (string $code): bool => $code !== '',
        )));
    }

    public function audit(PageKey $pageKey, array $blocks): array
    {
        $issues = [];
        $locale = $pageKey->locale !== 'default' ? $pageKey->locale : null;
        /** @var array<string, ?MenuDefinition> $memo */
        $memo = [];
        $this->inspectBlocks($locale, $blocks, $issues, $memo);

        return $issues;
    }

    /**
     * @param list<BlockInstance>              $blocks
     * @param list<AuditIssue>                 $issues
     * @param array<string, ?MenuDefinition>   $memo
     */
    private function inspectBlocks(?string $locale, array $blocks, array &$issues, array &$memo): void
    {
        foreach ($blocks as $block) {
            if ($block->type === MenuBlock::BLOCK_TYPE) {
                $issue = $this->auditMenuBlock($locale, $block, $memo);
                if ($issue !== null) {
                    $issues[] = $issue;
                }
            }

            foreach ($block->slots as $children) {
                $this->inspectBlocks($locale, $children, $issues, $memo);
            }
        }
    }

    /**
     * @param array<string, ?MenuDefinition> $memo
     */
    private function auditMenuBlock(?string $locale, BlockInstance $block, array &$memo): ?AuditIssue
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

        $menu = $this->resolveMenu($menuCode, $locale, $memo);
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

    /**
     * @param array<string, ?MenuDefinition> $memo
     */
    private function resolveMenu(string $menuCode, ?string $locale, array &$memo): ?MenuDefinition
    {
        if (array_key_exists($menuCode, $memo)) {
            return $memo[$menuCode];
        }

        $found = $this->menuStorage->find($menuCode, $locale);
        if ($found === null && $locale !== null) {
            $found = $this->menuStorage->find($menuCode, null);
        }

        return $memo[$menuCode] = $found;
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
