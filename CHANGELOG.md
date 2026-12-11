# Changelog

All notable changes to `liveux/page-builder-bundle` will be documented in this file.

## [0.1.2] - 2026-12-11

### Added
- **Dual AssetMapper & Webpack Encore Support:** Explicit Stimulus controller names (`liveux--page-builder--*`), `webpackMode: "eager"`, `exports` map (including `./package.json`), and `sideEffects` in `assets/package.json`; Symfony 8.2+ standalone `AssetMapperBundle` + legacy `FrameworkBundle` detection in `PageBuilderBundle`; `pb_asset_mode()`, `pb_asset_url()`, `pb_studio_entry_stylesheets()`, and `pb_studio_entry_javascripts()` Twig helpers so Studio renders cleanly under AssetMapper, Webpack Encore, or custom layouts even without `symfony/asset` or `importmap`.
- **GitHub Actions CI & Standalone Test Configuration:** Added `phpunit.xml.dist`, `composer.json` test scripts/dev-dependencies, and `.github/workflows/ci.yml` covering PHP 8.3/8.4 × Symfony 6.4/7.4/8.0 and Node 20/22.
- **Worker-Runtime `ResetInterface` Coverage:** Stateful services (`PageRenderer`, `PreviewContext`, `VariantAssigner`, `ReferenceExtractor`, `DefaultTemplateResolver`, `BlockIntegrityAuditRule`, `FaqBlock`, `MenuBlock`, `MissingMenuAuditRule`, and DataCollectors) reset cleanly between requests in FrankenPHP/RoadRunner/Messenger workers.

### Security
- **Cache, Preview & Subrequest Isolation:** Scoped `VariantAssigner` cookie tracking and `PageRenderer` metrics with `WeakMap<Request, ...>` / request attributes; marked ESI/fragment subrequests `Cache-Control: private, no-cache`, stripped `s-maxage`/`max-age`, and added `Vary: Cookie`; emitted preview headers (`no-store`, `noindex`, `no-referrer`) consistently across `renderPage()`, `hasPublishedPage()`, and `getPageMeta()` even on unsaved pages or `previewDraft: true`.
- **Input, RBAC & Sanitizer Hardening:** Hardened `PreviewTokenService` with HMAC domain separation and TTL caps, `BlockInstance::sanitizeStyleValue()` against CSS comments/expression/binding payloads, `PassThroughImageResolver` / `LinkValidator` against malformed `parse_url()` bypasses and `srcset` injection, `PageEditorComponent` / `HierarchySorterComponent` / `EntityPickerComponent` against payload/undo DoS and missing `RAW_HTML`/`EDIT_DRAFT` checks, `PublicInteractionController` against closed-slot form spoofing and array `InputBag::get()` payloads, `liveux_hub.html.twig` against `liveux_tab[]`, and `docs/index.html` + `docs/live-demo.html` against DOM XSS.

### Performance
- **Profiler, DBAL & Fragment Cache Optimization:** Scoped and bounded `PageBuilderDataCollector` telemetry per request (`MAX_RENDER_METRICS` cap, eliminating subrequest profile duplication); avoided fetching unnecessary `draft_json` payloads in `DoctrineDbalStorage::loadPublishedSummaries()`; added chunked `AuditPagesCommand` loading, `MissingMenuAuditRule` instance caching, and `AbstractPageBlock` single-schema construction; refined `PageRenderer` subtree cacheability and `BatchableBlockInterface` warm-cache preload fallback.

### Fixed
- **Storage, Renderer, Auditor & CLI:** Per-table `TableExistsException` handling and distinct PDO named parameters in `DoctrineDbalStorage`; `flock` read coordination and `O_TRUNC`-safe write fallback in `JsonFileStorage`; upgrader-aware `BlockIntegrityAuditRule`; inactive `core.navigation` exclusion in `MissingMenuAuditRule`; strict `ImportPageCommand` JSON/`--key` validation; isolated `PublishScheduledCommand` error reporting; `PageKey` constructor canonicalization and strict ISO `LocalDateTimeParser` checks; A/B sticky cookie and empty `experimentKey` parity in `PublicInteractionController`.
- **Frontend, CSS, Translations & A11y:** Turbo-safe `core.form` AJAX submission (`data-turbo="false"`, `HTMLFormElement.prototype.reset`, `turbo:before-cache` cleanup); Morphdom-safe Hero Slider autoplay and WAI-ARIA RTL tabs keyboard navigation; video facade focus management; Stimulus 3 `initialize()` / Turbo selection lifecycle fixes; mobile Hero/Columns/Countdown/Studio CSS specificity and WCAG contrast fixes; fixed `@PageBuilderBundle` route hint and CLI docs parity; synced all 12 locale catalogs (182 keys each).

## [0.1.1] - 2026-12-08

### Added
- **Unified LiveUX Profiler Hub:** Added `LiveUXHubDataCollector` and `LiveUXProfilerHubPass` grouping installed LiveUX bundle telemetry under a unified WebProfiler tab (`templates/profiler/liveux_hub.html.twig`).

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
