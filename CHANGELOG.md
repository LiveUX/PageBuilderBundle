# Changelog

All notable changes to `liveux/page-builder-bundle` will be documented in this file.

## [0.1.0] - 2026-12-07

### Added
- **Zero-Entity-Coupling Storage:** Built-in `DoctrineDbalStorage` (auto-created tables with `FOR UPDATE` row locking, optimistic versioning, revisions, and reference index), `JsonFileStorage` (zero-database `flock` + atomic writes), and `InMemoryStorage`.
- **Visual Studio & LiveComponent Editor:** Drag-and-drop block canvas, Layer Tree outline, responsive viewport switcher (Desktop / Tablet / Mobile), keyboard shortcuts (`Ctrl/Cmd+S`, `Ctrl/Cmd+Z`, `Esc`), and standalone `/admin/page-builder` Studio shell.
- **16 Domain-Agnostic Core Blocks:** `core.hero_slider`, `core.image_banner`, `core.announcement`, `core.countdown`, `core.cta`, `core.feature_grid`, `core.testimonials`, `core.logo_cloud`, `core.faq` (with FAQPage JSON-LD), `core.video` (click-to-load YouTube/Vimeo/MP4 facade), `core.rich_text`, `core.columns` (nested slots), `core.spacer`, `core.form` (CSRF + honeypot + `PageFormSubmittedEvent`), `core.ab_test` (sticky cookie variant split), and `core.raw_html` (permission-guarded).
- **Extensible Block & Schema System:** `#[AsPageBlock]` attribute, declarative `BlockSchema` (`text`, `textarea`, `rich_text`, `number`, `toggle`, `select`, `link`, `media`, `datetime`, `color_token`, `entity_picker`, `repeater`, `code`), `SlotContainerInterface`, `BlockUpgraderInterface`, `BatchableBlockInterface`, `CacheableBlockInterface`, and `CacheVaryingBlockInterface`.
- **Editorial Workflow:** Page-level SEO & Open Graph (`liveux_page_meta()`, `liveux_page_head()`), Scheduled Publish (`liveux:page-builder:publish-scheduled`), HMAC-signed Draft Preview Links (`?pb_preview=`), Reusable Saved Sections, Page Copy/Clone, and Revision History with Visual Diff.
- **PageAuditor (`#[AsPageAuditRule]`):** Live and CLI health checks (`liveux:page-builder:audit`) with 1-click Auto-Fix for broken references, schedule conflicts, ghost devices, missing alt text, and unsafe links.
- **Visual Hierarchy Sorter (`#[AsHierarchyProvider]`):** Reusable drill-down drag-and-drop tree sorter with bulk visibility toggles and cover image editing.
- **Searchable Entity Picker (`EntityPickerProviderInterface`):** Keyboard-navigable (`↑`/`↓`/`Enter`/`Esc`) live search-and-select combobox with automatic plain-input fallback.
- **Security Hardening:** Granular RBAC voter (`PageBuilderVoter`), DOM allowlist HTML sanitizer (`ContentSanitizer`), strict URL/media validation (`LinkValidator`), optional Symfony RateLimiter integration (`rate_limiters.form` / `rate_limiters.track`), and strict CSP/XSS protections.
- **Ecosystem Bridges:** Optional two-way integrations with `liveux/file-manager-bundle` and `liveux/menu-builder-bundle`.
- **12 Built-in Languages:** `ar` (RTL), `de`, `en`, `es`, `fr`, `it`, `ja`, `nl`, `pl`, `pt`, `tr`, `zh_CN`.
- **Interactive Zero-Backend HTML Playground:** Standalone English live demo under `docs/index.html` and `docs/live-demo.html`.
