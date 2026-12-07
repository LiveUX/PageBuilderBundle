<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/images/banner-dark.png">
    <source media="(prefers-color-scheme: light)" srcset="docs/images/banner-light.png">
    <img src="docs/images/banner-light.png" alt="LiveUX PageBuilderBundle — Visual Page Builder & Hierarchy Sorter for Symfony UX" width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://liveux.github.io/PageBuilderBundle/"><img src="https://img.shields.io/badge/Live_Demo-Try_in_Browser_(Zero_Backend)-0EA5E9?style=for-the-badge&logo=googlechrome&logoColor=white" alt="Interactive Live Demo"></a>
  <a href="https://packagist.org/packages/liveux/page-builder-bundle"><img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.3+"></a>
  <a href="https://symfony.com"><img src="https://img.shields.io/badge/Symfony-6.4%20%7C%207.2%20%7C%208.x-000000?style=for-the-badge&logo=symfony&logoColor=white" alt="Symfony 6.4 / 7.2 / 8.x"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-10B981?style=for-the-badge" alt="MIT License"></a>
</p>

<h1 align="center">LiveUX PageBuilderBundle</h1>

<p align="center">
  <strong>Zero-entity-coupling Visual Page Builder &amp; Hierarchy Sorter for Symfony UX</strong><br />
  LiveComponent • Stimulus • AssetMapper • 16+ Core Blocks • Draft / Publish &amp; Revisions • PageAuditor • 12 Languages (RTL)
</p>

> **Try it right now — Zero Backend Required:** Open the [Interactive HTML Playground](https://liveux.github.io/PageBuilderBundle/) (or view [`docs/index.html`](docs/index.html) / [`docs/live-demo.html`](docs/live-demo.html) locally in any browser) to drag blocks, edit settings, compare revisions, run PageAuditor auto-fixes, switch Dark/Light &amp; RTL, and test A/B layouts live.

---

## Documentation (Beginner-Friendly Step-by-Step Guides)

- **[English Complete Guide (`docs/en/README.md`)](docs/en/README.md)** — Starts from zero knowledge: explains every concept, 5-minute setup, custom blocks, caching, security, CLI commands, and troubleshooting.
- **[Türkçe Kapsamlı Rehber (`docs/tr/README.md`)](docs/tr/README.md)** — Hiç bilmeyen birine anlatır gibi sıfırdan kurulum, kavramlar sözlüğü, özel blok yazımı, önbellekleme, güvenlik ve sorun giderme.
- **[Interactive English HTML Demo (`docs/index.html`)](docs/index.html)** — Standalone browser playground with zero PHP/database setup.

---

## Key Features

### Visual Studio &amp; Editor UX
- **Built-in Standalone Studio (`/admin/page-builder`):** Mount 1 route file and get a full responsive Page Studio immediately — or embed `<twig:LiveUX:PageBuilder:PageEditor />` inside your existing admin panel.
- **Drag-and-Drop Canvas &amp; Layer Tree:** Reorder top-level sections and nested slot children visually with floating action bars, lock/hide toggles, and live preview.
- **Responsive Viewport Switcher:** Preview Desktop, Tablet (`760px`), and Mobile (`416px`) layouts directly inside the editor.
- **Keyboard Shortcuts &amp; Accessibility:** `Ctrl/Cmd+S` save draft, `Ctrl/Cmd+Z` undo, `Esc` close drawer/modals, roving tabindex, focus-trapped modals, ARIA labels, and `prefers-reduced-motion` support.
- **Visual Hierarchy Sorter (`#[AsHierarchyProvider]`):** Reusable drill-down drag-and-drop tree sorter for categories, menus, albums, or course modules with bulk show/hide and cover image editing.

### Zero-Entity Storage &amp; Architecture
- **Zero `App\Entity` Coupling:** Never modifies your Doctrine entities. Choose between:
  - **`DoctrineDbalStorage`** — Auto-created DBAL tables (`pages`, `revisions`, `references`) with row-level `FOR UPDATE` locking, optimistic versioning, and batch `loadMany()`.
  - **`JsonFileStorage`** — Zero-database quickstart saving atomically to `var/page-builder/*.json` with `flock()` safety.
  - **`InMemoryStorage`** — Instant unit testing with zero I/O.
- **Extensible `#[AsPageBlock]` System:** Register custom blocks with one PHP attribute and a declarative `BlockSchema` (`text`, `textarea`, `rich_text`, `number`, `toggle`, `select`, `link`, `media`, `datetime`, `color_token`, `entity_picker`, `repeater`, `code`) — the settings drawer renders automatically.
- **Zero-Assumption Scoped CSS &amp; Theme Fallback:** Scoped `.pb-*` styles automatically inherit host Shadcn/Tailwind CSS variables when present, with a 3-step template override chain (`theme -> default -> bundle`).

### 16+ Domain-Agnostic Core Blocks
- **Hero &amp; Media:** `core.hero_slider` (LCP-optimized with mobile image), `core.image_banner`, `core.video` (click-to-load YouTube / Vimeo / MP4 facade — zero third-party cookies until play).
- **Marketing &amp; Conversion:** `core.announcement` (dismissible strip), `core.countdown` (auto-hides on deadline), `core.cta`, `core.feature_grid`, `core.testimonials`, `core.logo_cloud`.
- **Content &amp; Layout:** `core.rich_text` (DOM-sanitized HTML), `core.faq` (zero-JS accordion + `FAQPage` JSON-LD), `core.columns` (2-col / 3-col nested slots), `core.spacer`.
- **Interactive &amp; Advanced:** `core.form` (CSRF + honeypot + `PageFormSubmittedEvent`), `core.ab_test` (sticky cookie Variant A / B split with click attribution), `core.raw_html` (strictly permission-guarded).

### Editorial Workflow &amp; Quality Assurance
- **Draft / Publish &amp; Optimistic Locking:** Edit safely in draft while visitors see the published version; prevents silent overwrites when two editors open the same page.
- **Page-Level SEO &amp; Open Graph:** Manage `<title>`, meta description, `og:image`, and `noindex` per page via `liveux_page_meta()` and `liveux_page_head()`.
- **Scheduled Publish:** Freeze a draft snapshot to go live automatically at a future date/time (`liveux:page-builder:publish-scheduled`).
- **Shareable Signed Draft Preview Links:** Generate time-limited HMAC-SHA256 `?pb_preview=...` links with `Cache-Control: no-store, private` and `X-Robots-Tag: noindex, nofollow`.
- **Reusable Saved Sections, Page Clone &amp; Visual Revision Diff:** Save any block as a reusable section, clone pages across codes/locales/themes, and compare revisions block-by-block (`Added` / `Removed` / `Changed` / `Moved`).
- **PageAuditor (`#[AsPageAuditRule]`):** Real-time and CLI health score (`0–100`) with 1-click Auto-Fix for broken references, schedule conflicts, ghost devices, missing alt text, and unsafe links.

### Performance &amp; Security
- **N+1 Query Protection:** Implement `BatchableBlockInterface` to batch-load database records once per block type across the entire page (including nested slots).
- **Fragment Caching &amp; Instant Tag Invalidation:** Implement `CacheableBlockInterface` + `CacheVaryingBlockInterface` (for B2B price groups, currency, or locale) with `PageBuilderCacheInvalidator` and `liveux:page-builder:cache:clear`.
- **Defense-in-Depth Security:** Granular RBAC `PageBuilderVoter`, DOM allowlist `ContentSanitizer` (strips `<script>`, `<svg>`, event handlers, enforces `rel="noopener noreferrer"`), strict `LinkValidator`, optional Symfony `RateLimiter` integration for public forms &amp; tracking beacons, and strict open-redirect protection.

### Ecosystem Bridges &amp; Localization
- **Searchable Entity Picker (`EntityPickerProviderInterface`):** Turn any domain model (products, posts, authors) into a live keyboard-navigable combobox; falls back gracefully to a plain input when no provider is registered.
- **Two-Way LiveUX FileManager Bridge:** Auto-registers media picker integration and `AssetUsageCheckerInterface` when `liveux/file-manager-bundle` is installed.
- **Two-Way LiveUX MenuBuilder Bridge:** Auto-registers `core.navigation` (with inline menu creation &amp; embedded editor modal), `PageBuilderMenuSource`, and `MissingMenuAuditRule` when `liveux/menu-builder-bundle` is installed.
- **12 Built-In UI Languages (including Block &amp; Group Labels):** `ar` (RTL), `de`, `en`, `es`, `fr`, `it`, `ja`, `nl`, `pl`, `pt`, `tr`, `zh_CN`.

---

## 5-Minute Quick Start (Zero-to-Live)

### 1. Install the Bundle

```bash
composer require liveux/page-builder-bundle symfony/asset-mapper symfony/asset
```

### 2. Mount the Built-In Studio Routes

Create `config/routes/liveux_page_builder.yaml`:

```yaml
liveux_page_builder_studio:
    resource: '@PageBuilderBundle/config/routes.php'
    prefix: /admin/page-builder
```

### 3. Register the Stimulus Controllers

In `assets/stimulus_bootstrap.js`:

```js
import { startStimulusApp } from '@symfony/stimulus-bundle';
import CanvasController from '@liveux/page-builder-bundle/controllers/canvas_controller.js';
import EntityPickerController from '@liveux/page-builder-bundle/controllers/entity_picker_controller.js';
import HierarchySorterController from '@liveux/page-builder-bundle/controllers/hierarchy_sorter_controller.js';

const app = startStimulusApp();
app.register('liveux--page-builder--canvas', CanvasController);
app.register('liveux--page-builder--entity-picker', EntityPickerController);
app.register('liveux--page-builder--hierarchy-sorter', HierarchySorterController);
```

### 4. Design &amp; Render Your First Page

1. Open `/admin/page-builder` in your browser, add blocks to the `home` page, and click **Publish**.
2. Render it anywhere in your Twig templates:

```twig
{# In your layout <head> #}
{{ liveux_page_head('home') }}
<link rel="stylesheet" href="{{ asset('@liveux/page-builder-bundle/styles/page-builder-frontend.css') }}">
<script src="{{ asset('@liveux/page-builder-bundle/frontend/page-builder-frontend.js') }}" defer></script>

{# In your page body #}
<main class="pb-root">
    {{ liveux_page('home') }}
</main>
```

> **No database yet?** If `doctrine/dbal` is not configured, the bundle automatically saves pages to `var/page-builder/*.json`. Ready for production? Switch `storage.driver: doctrine_dbal` — tables are created automatically. See the [English Complete Guide](docs/en/README.md) or [Türkçe Rehber](docs/tr/README.md) for every step in detail.

---

## CLI Commands

| Command | Purpose |
|---|---|
| `php bin/console liveux:page-builder:doctor` | Verifies storage, cache, timezone, bridges, and validates every registered block schema. |
| `php bin/console liveux:page-builder:audit` | Runs `PageAuditor` across all pages and prints health scores (`0–100`) and issues. |
| `php bin/console liveux:page-builder:blocks` | Lists all registered core and custom `#[AsPageBlock]` blocks with groups and slot support. |
| `php bin/console liveux:page-builder:export <code>` | Exports a page document as portable JSON (blocks + SEO meta). |
| `php bin/console liveux:page-builder:import <code> <file>` | Safely imports and sanitizes a JSON page file (enforces size, depth, and permission limits). |
| `php bin/console liveux:page-builder:publish-scheduled` | Promotes due scheduled snapshots into permanent published revisions (cron-friendly). |
| `php bin/console liveux:page-builder:cache:clear` | Invalidates cached PageBuilder fragments (`--tags=...` supported on tag-aware pools). |

---

## Requirements

- PHP `>= 8.3`
- Symfony `6.4`, `7.2+`, or `8.0+`
- `symfony/ux-live-component`, `symfony/ux-twig-component`, `symfony/stimulus-bundle`

## License

Released under the [MIT License](LICENSE).
