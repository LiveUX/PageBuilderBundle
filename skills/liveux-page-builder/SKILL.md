---
name: liveux-page-builder
description: Guide for building custom #[AsPageBlock] blocks, #[AsPageAuditRule] rules, #[AsHierarchyProvider] sorters, and theme bridges with liveux/page-builder-bundle.
---

# LiveUX PageBuilderBundle Skill

- Keep all custom application blocks in `src/PageBuilder/Block/` and decorate them with `#[AsPageBlock(type: 'app.slug', label: '...', group: '...')]`.
- Implement `BatchableBlockInterface` whenever a block queries Doctrine entities to avoid N+1 queries on pages with multiple instances.
- Return `false` from `shouldRender()` when a referenced entity is deleted or inactive so the storefront degrades gracefully without errors.
- Decorate `TemplateResolverInterface` to prepend custom theme namespaces (e.g. `@tema/page_builder/blocks/...`).
- Run `php bin/console liveux:page-builder:doctor` and `php bin/console liveux:page-builder:audit` after adding new blocks or rules.
