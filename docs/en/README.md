<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../images/banner-dark.png">
    <source media="(prefers-color-scheme: light)" srcset="../images/banner-light.png">
    <img src="../images/banner-light.png" alt="LiveUX PageBuilderBundle — Visual Page Builder & Hierarchy Sorter for Symfony UX" width="100%">
  </picture>
</p>

# LiveUX PageBuilderBundle — Complete Step-by-Step Guide (EN)

This guide assumes **zero prior knowledge** of `liveux/page-builder-bundle` (or even Symfony UX LiveComponents). By the end of Step 5, you will have a working visual page designer and a live published page in a brand-new Symfony 6.4 / 7.2 / 8.x application — **without needing Tailwind, Bootstrap, a database, or a custom admin panel**.

> **Want to try it before installing?** Open the zero-backend [Interactive HTML Playground](../index.html) directly in your browser.

---

## Core Concepts (Explained Simply)

If you have never used a visual page builder in Symfony before, here are the 6 terms you will see in this guide:

| Term | Plain-English Meaning |
|---|---|
| **PageKey (`code`, `locale`, `theme`)** | A unique address for a page, e.g. `home` in `en` for the `default` theme (`home::en::default::default`). |
| **Block (`#[AsPageBlock]`)** | A single building piece on a page (such as a Hero Slider, FAQ accordion, CTA banner, or your own custom product grid). |
| **Slot (`SlotContainerInterface`)** | A nested drop-zone inside a layout block (like Left Column / Right Column in `core.columns`, or Variant A / Variant B in `core.ab_test`). |
| **Draft vs. Published** | Editors work on a private **Draft**. Visitors only see the **Published** snapshot until you click **Publish** (or a **Scheduled** time arrives). |
| **Revision** | An automatic historical backup saved every time you publish, so you can compare changes (**Diff**) and roll back in 1 click. |
| **PageAuditor** | A built-in assistant that scores your page (`0–100`), warns about missing image `alt` text, broken links, or bad schedules, and offers 1-click **Auto-Fix**. |

---

## How Does PageBuilder Work? (The Big Picture)

Think of PageBuilder in two simple halves:
1. **Design Side (Studio / Editor):** An admin opens `/admin/page-builder`, picks a page code (like `home`, `about`, or `landing_summer`), drags and edits blocks, saves a **Draft**, and clicks **Publish**.
2. **Public Side (Your Storefront / Website):** Anywhere in your Twig templates, you print `{{ liveux_page('home') }}`. The bundle renders the published blocks with zero boilerplate.

---

## Step 1: Install the Bundle in a Fresh Symfony 8.2 App

```bash
composer require liveux/page-builder-bundle symfony/asset-mapper symfony/asset
```

Verify that `LiveUX\PageBuilderBundle\PageBuilderBundle` is registered in `config/bundles.php` (Symfony Flex adds it automatically):

```php
// config/bundles.php
return [
    // ...
    LiveUX\PageBuilderBundle\PageBuilderBundle::class => ['all' => true],
];
```

Check your installation at any time with:

```bash
php bin/console liveux:page-builder:doctor
```

---

## Step 2: Choose Where Pages Are Stored (Zero-DB JSON vs. Database)

Create `config/packages/liveux_page_builder.yaml`:

### Option A — Zero Database (Fastest Start, Saves to `var/page-builder/*.json`)
If Doctrine DBAL is not installed, the bundle **automatically** uses JSON file storage. You can also set it explicitly:

```yaml
# config/packages/liveux_page_builder.yaml
liveux_page_builder:
    ui_preset: default
    storage:
        driver: json
        json_dir: '%kernel.project_dir%/var/page-builder'
```

### Option B — Database Storage (Doctrine DBAL, Zero ORM Entities Required)
For production apps with MySQL, PostgreSQL, or SQLite (`composer require doctrine/dbal doctrine/doctrine-bundle`):

```yaml
# config/packages/liveux_page_builder.yaml
liveux_page_builder:
    ui_preset: default # default | tailwind | bootstrap5 | custom
    max_slot_depth: 2
    storage:
        driver: doctrine_dbal
        table_prefix: liveux_pb_
        auto_create_tables: true # creates liveux_pb_pages, liveux_pb_revisions, liveux_pb_references automatically
    security:
        editor_role: ROLE_ADMIN
        raw_html_role: ROLE_SUPER_ADMIN
        allow_raw_html: false
```

---

## Step 3: Register the Stimulus Controllers (AssetMapper or Webpack Encore)

### Option A — AssetMapper (Zero-Build)

Add the bundle's Stimulus controllers to `importmap.php`:

```php
// importmap.php
return [
    // ... existing entries
    '@liveux/page-builder-bundle/controllers/canvas_controller.js' => [
        'path' => '@liveux/page-builder-bundle/controllers/canvas_controller.js',
    ],
    '@liveux/page-builder-bundle/controllers/entity_picker_controller.js' => [
        'path' => '@liveux/page-builder-bundle/controllers/entity_picker_controller.js',
    ],
    '@liveux/page-builder-bundle/controllers/hierarchy_sorter_controller.js' => [
        'path' => '@liveux/page-builder-bundle/controllers/hierarchy_sorter_controller.js',
    ],
];
```

Register them in `assets/stimulus_bootstrap.js` (or enable `@liveux/page-builder-bundle` in `assets/controllers.json`):

```js
// assets/stimulus_bootstrap.js
import { startStimulusApp } from '@symfony/stimulus-bundle';
import CanvasController from '@liveux/page-builder-bundle/controllers/canvas_controller.js';
import EntityPickerController from '@liveux/page-builder-bundle/controllers/entity_picker_controller.js';
import HierarchySorterController from '@liveux/page-builder-bundle/controllers/hierarchy_sorter_controller.js';

const app = startStimulusApp();
app.register('liveux--page-builder--canvas', CanvasController);
app.register('liveux--page-builder--entity-picker', EntityPickerController);
app.register('liveux--page-builder--hierarchy-sorter', HierarchySorterController);
```

### Option B — Webpack Encore (`@symfony/webpack-encore` + `@symfony/stimulus-bridge`)

1. Add the bundle's assets package to `package.json` and install dependencies:
   ```json
   "devDependencies": {
       "@liveux/page-builder-bundle": "file:vendor/liveux/page-builder-bundle/assets"
   }
   ```
   Then run `npm install` (or `yarn install`).
2. Enable the 3 controllers in `assets/controllers.json` (`@symfony/stimulus-bridge` automatically registers them as `liveux--page-builder--canvas`, `liveux--page-builder--entity-picker`, and `liveux--page-builder--hierarchy-sorter`):
   ```json
   {
       "controllers": {
           "@liveux/page-builder-bundle": {
               "canvas": { "enabled": true, "webpackMode": "eager" },
               "entity-picker": { "enabled": true, "webpackMode": "eager" },
               "hierarchy-sorter": { "enabled": true, "webpackMode": "eager" }
           }
       }
   }
   ```
3. Import the storefront runtime & CSS in your Webpack entrypoint (`assets/app.js` for storefront, and `page-builder.css` in your admin/Studio entry):
   ```js
   // Public storefront entry (assets/app.js)
   import '@liveux/page-builder-bundle/styles/page-builder-frontend.css';
   import '@liveux/page-builder-bundle/frontend/page-builder-frontend.js';

   // Studio / admin entry (or app.js if using the standalone Studio)
   import '@liveux/page-builder-bundle/styles/page-builder.css';
   ```
   The standalone Studio layout (`@LiveUXPageBuilder/studio/layout.html.twig`) automatically detects Webpack Encore and renders `encore_entry_link_tags('app')` / `encore_entry_script_tags('app')` when AssetMapper is not installed.

> **Performance tip for large apps:** Instead of eager imports in `app.js`, you can lazy-load all three controllers only inside your admin entrypoint (`assets/panel.js`) so your public storefront loads 0 KB of editor JavaScript.

---

## Step 4: Open the Visual Designer (2 Ways)

### Way A — Built-in Standalone Studio (Recommended, 3 Lines of YAML)
Create `config/routes/liveux_page_builder.yaml`:

```yaml
# config/routes/liveux_page_builder.yaml
liveux_page_builder:
    resource: '@PageBuilderBundle/config/routes.php'
    prefix: /admin/page-builder
```

That gives you 3 ready-to-use pages immediately:
- `GET /admin/page-builder/` — **Pages Dashboard** (list all pages + create/open any page code)
- `GET /admin/page-builder/edit/{code}` — **Visual Page Editor** (e.g. `/admin/page-builder/edit/home`)
- `GET /admin/page-builder/hierarchy/{provider}` — **Visual Hierarchy Sorter**

### Way B — Embed Inside Your Own Admin Panel or EasyAdmin
If you already have an admin layout (`admin_base.html.twig`), you do NOT need the built-in Studio routes. Just create a controller action and embed the LiveComponent directly:

```twig
{# templates/admin/page_editor.html.twig #}
{% extends 'admin_base.html.twig' %}

{% block stylesheets %}
    {{ parent() }}
    <link rel="stylesheet" href="{{ asset('@liveux/page-builder-bundle/styles/page-builder.css') }}">
{% endblock %}

{% block body %}
    <twig:LiveUX:PageBuilder:Editor page="home" locale="en" theme="default" />
{% endblock %}
```

---

## Step 5: Display the Designed Page on Your Website

Create a normal Symfony controller (for example, your homepage or a dynamic landing page `/page/{slug}`):

```php
// src/Controller/HomeController.php
namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function index(): Response
    {
        return $this->render('home.html.twig');
    }
}
```

Render the published page in `templates/home.html.twig`:

```twig
<!DOCTYPE html>
<html>
<head>
    <link rel="stylesheet" href="{{ asset('@liveux/page-builder-bundle/styles/page-builder-frontend.css') }}">
    <script defer src="{{ asset('@liveux/page-builder-bundle/frontend/page-builder-frontend.js') }}"></script>
</head>
<body class="pb-root">
    <main style="max-width: 1120px; margin: 24px auto; padding: 0 16px;">
        {% if liveux_page_exists('home') %}
            {{ liveux_page('home') }}
        {% else %}
            <p>No page published yet. Visit <a href="/admin/page-builder">/admin/page-builder</a> to design it!</p>
        {% endif %}
    </main>
</body>
</html>
```

Now open `/admin/page-builder`, open `home`, add blocks, click **Publish**, and refresh `/` — your designed page is live!

---

## Step 6: Security & Multi-Firewall Configuration

- **Single firewall (`main`) apps:** Protect `/admin/page-builder` and `/_components/LiveUX:PageBuilder` in `config/packages/security.yaml`:
  ```yaml
  access_control:
      - { path: ^/admin/page-builder, roles: ROLE_ADMIN }
      - { path: ^/_components/LiveUX:PageBuilder, roles: ROLE_ADMIN }
  ```
- **Multi-firewall apps (separate `panel` / `admin` firewall + `main` storefront firewall):**
  Make sure your admin firewall `pattern` ALSO matches `_components/LiveUX:PageBuilder`! Otherwise Symfony routes LiveComponent AJAX calls to `main` and redirects admins to the storefront login page:
  ```yaml
  firewalls:
      admin:
          pattern: ^/(admin|_components/(Admin|LiveUX:PageBuilder))
  ```

---

## Step 7: Create Your Own Custom Block (`#[AsPageBlock]`)

Zero YAML registration, zero custom drawer forms. Just add one PHP class + one Twig template:

```php
// src/PageBuilder/Block/FeaturedPostsBlock.php
namespace App\PageBuilder\Block;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;

#[AsPageBlock(
    type: 'app.featured_posts',
    label: 'Featured Posts',
    group: 'Blog',
    description: 'Displays the latest published articles.',
)]
final class FeaturedPostsBlock extends AbstractPageBlock
{
    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Section Title', 'Latest Articles', true)
            ->addNumber('limit', 'Post Count', 4, 1, 12);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        // Load posts from your repository here (implement BatchableBlockInterface to avoid N+1!)
        $data['posts'] = [];

        return $data;
    }

    public function getTemplate(BlockContext $context): ?string
    {
        return 'page_builder/blocks/featured_posts.html.twig';
    }
}
```

The block immediately appears in the visual editor's Block Library and its Settings Drawer fields are generated automatically.

---

## Step 8: Visual Hierarchy Sorter (`#[AsHierarchyProvider]`)

To visually drag-and-drop sort any tree (Categories, Menus, Course Modules, Albums):
1. Implement `LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface`.
2. Tag the class with `#[AsHierarchyProvider(alias: 'categories', label: 'Categories', supportsCoverEdit: true)]`.
3. Visit `/admin/page-builder/hierarchy/categories` OR embed `<twig:LiveUX:PageBuilder:HierarchySorter provider="categories" />` anywhere.

---

## Step 9: CLI Commands & Troubleshooting

| Command | Purpose |
| :--- | :--- |
| `php bin/console liveux:page-builder:doctor` | Verifies storage adapter, template/image resolvers, registered blocks, and bridges |
| `php bin/console liveux:page-builder:blocks` | Lists all registered `#[AsPageBlock]` blocks |
| `php bin/console liveux:page-builder:audit` | Runs `PageAuditor` mistake checks across all stored pages |
| `php bin/console liveux:page-builder:export home` | Exports a page document as JSON |
| `php bin/console liveux:page-builder:import page.json --publish` | Imports a JSON page into draft (and optionally publishes) |
| `php bin/console liveux:page-builder:publish-scheduled` | Promotes due scheduled snapshots into formal published revisions (cron/scheduler) |
| `php bin/console liveux:page-builder:cache:clear [--tag=products]` | Invalidates cached block fragments (requires a tag-aware `cache_pool`) |

`doctor` also builds the schema of every registered block, so a broken `getSchema()` fails in CI instead of crashing the Studio editor.

---

## Step 10: Built-in Core Blocks (No App Entities Required)

Every block below works in any Symfony app out of the box: no products, categories, or database tables needed.

| Block | Type | Highlights |
| :--- | :--- | :--- |
| Hero Slider | `core.hero_slider` | Multiple slides, mobile image, autoplay, LCP-optimized first slide |
| Image Banner | `core.image_banner` | Single clickable responsive banner, optional mobile image, aspect-ratio presets |
| Announcement Bar | `core.announcement` | Slim notice strip, optional link, dismissible |
| Countdown Timer | `core.countdown` | Live ticking timer; auto-hides (or shows a message) when the deadline passes |
| Call to Action | `core.cta` | Heading, text, and a primary button |
| Feature / Trust Grid | `core.feature_grid` | Icon + title + text items: benefits, services, or a "free shipping / secure payment" strip |
| Testimonials | `core.testimonials` | Quote cards with star rating, avatar, and role |
| Logo Cloud | `core.logo_cloud` | Partner/client logos with grayscale-to-color hover |
| FAQ Accordion | `core.faq` | Zero-JS `<details>` accordion with optional schema.org FAQPage markup (emitted once per page). Note: since 2023 Google shows FAQ rich results mainly for government/health sites; the markup is still valid for other search engines |
| Video Embed | `core.video` | YouTube / Vimeo / MP4; click-to-load facade (no player scripts or cookies until play) |
| Rich Text | `core.rich_text` | Sanitized HTML content |
| Columns | `core.columns` | 2 or 3 columns with nested blocks |
| Spacer / Divider | `core.spacer` | Vertical spacing with an optional line |
| Contact / Custom Form | `core.form` | Configurable fields, CSRF + honeypot protection, AJAX submit, dispatches `PageFormSubmittedEvent` |
| A/B Test Experiment | `core.ab_test` | Side-by-side Variant A & Variant B slots in Studio; sticky cookie assignment on storefront |
| Custom HTML | `core.raw_html` | Sanitized by default; raw mode only with `allow_raw_html` + `PB_RAW_HTML` permission |
| Navigation Menu *(optional)* | `core.navigation` | Auto-registered when `liveux/menu-builder-bundle` is installed; includes inline quick-create, embedded modal editor, `PageBuilderMenuSource`, and `MissingMenuAuditRule` (`menu_builder.allowed_menus`, `menu_builder.editor_url_pattern`) |

All core blocks use the `--pb-*` CSS tokens (they inherit your Tailwind/Shadcn colors), logical CSS properties (RTL-ready), and the bundle's CSP-safe frontend script (`page-builder-frontend.js`) for the slider, countdown, and video.

---

## Step 11: Searchable Entity Picker for Your Own Data

Blocks can declare a field that points to *your* data:

```php
BlockSchema::create()->addEntityPicker('postIds', 'Featured Posts', refType: 'post', multiple: true);
```

Without anything else, the editor shows a plain ID text field. To turn it into a live search-and-select picker, implement one interface (autoconfigured, no YAML):

```php
use LiveUX\PageBuilderBundle\Contract\EntityPickerProviderInterface;

final class PostPickerProvider implements EntityPickerProviderInterface
{
    public function __construct(private readonly PostRepository $posts) {}

    public function getRefType(): string { return 'post'; }

    public function search(string $query, int $limit = 10): array
    {
        return array_map(
            static fn (Post $p): array => ['id' => $p->getId(), 'label' => $p->getTitle(), 'hint' => $p->getCategoryName()],
            $this->posts->searchByTitle($query, $limit),
        );
    }

    public function getLabels(array $ids): array
    {
        $labels = [];
        foreach ($this->posts->findBy(['id' => $ids]) as $p) {
            $labels[(string) $p->getId()] = $p->getTitle();
        }

        return $labels;
    }
}
```

The value is stored as a comma-separated ID string (`"3,7,12"`). Use `EntityPickerRegistry::sanitizeIds($data['postIds'])` in your block's `resolve()` to read it safely. Deleted IDs show up as ⚠ warning chips in the editor.

---

## Step 12: Fragment Caching & Instant Invalidation

1. Point the bundle at a tag-aware pool:

```yaml
# config/packages/cache.yaml
framework:
    cache:
        pools:
            app.page_builder:
                adapter: cache.app
                tags: true

# config/packages/liveux_page_builder.yaml
liveux_page_builder:
    cache_pool: app.page_builder
```

2. Make heavy blocks cacheable with `CacheableBlockInterface` (`isCacheable()`, `getCacheTtl()`, `getCacheTags()`). Return `false` from `isCacheable()` for user-specific output (e.g. logged-in prices).
3. When your data changes, invalidate the matching tags:

```php
public function __construct(private readonly PageBuilderCacheInvalidator $invalidator) {}

// after saving a post:
$this->invalidator->invalidateTags(['posts']);
```

Editing a block in Studio never needs manual invalidation: the cache key includes the block's content.

### Different HTML per audience (customer groups, currency, locale)

If a block's output depends on *who* is viewing (e.g. B2B price groups), don't disable caching for logged-in users. Implement `CacheVaryingBlockInterface` instead, and one fragment is cached per variant:

```php
final class PriceListBlock extends AbstractPageBlock implements CacheVaryingBlockInterface
{
    public function getCacheVaryKey(BlockContext $context): string
    {
        return 'group:' . ($this->security->getUser()?->getCustomerGroupId() ?? 'guest');
    }
    // + isCacheable(), getCacheTtl(), getCacheTags()
}
```

Keep the number of variants small. Never return a per-user value such as a user ID.

---

## Step 13: Timezone of Your Editors

Date inputs in Studio (block schedules, countdown end times) carry no timezone. They are interpreted in `liveux_page_builder.timezone`, which defaults to PHP's `date.timezone`. If your server runs PHP in UTC but your team works in another timezone, set it explicitly. Otherwise campaigns start and end hours early or late:

```yaml
liveux_page_builder:
    timezone: Europe/Istanbul
```

`php bin/console liveux:page-builder:doctor` shows the active value.

---

## Step 14: SEO Meta, Scheduled Publish, Preview Links, Saved Sections & Revision Diff

- **Page-Level SEO & Open Graph:** Edit Title, Description, `og:image`, and `noindex` in the Studio **SEO** panel, then output them in your layout:
  ```twig
  {% set meta = liveux_page_meta('home') %}
  <title>{{ meta.title|default('My App') }}</title>
  {{ liveux_page_head('home') }}
  ```
- **Scheduled Publish:** Click **Schedule** in Studio to freeze the current draft and publish it automatically at a future date/time. Visitors see the scheduled snapshot immediately once due; optionally run `php bin/console liveux:page-builder:publish-scheduled` on a cron to create permanent revision records and dispatch `PagePublishedEvent`.
- **Shareable Draft Preview Links:** Configure `liveux_page_builder.preview.url_patterns` (or implement `PreviewUrlResolverInterface`):
  ```yaml
  liveux_page_builder:
      preview:
          url_patterns:
              home: '/'
              '*': '/page/{code}'
          ttl_seconds: 3600
  ```
  Click **Preview Link** in Studio to generate a signed `?pb_preview=...` URL. Any template calling `liveux_page()` automatically renders the draft and adds `Cache-Control: no-store, private` + `X-Robots-Tag: noindex, nofollow`.
- **Saved Sections, Page Copy & Revision Compare:** Save any block as a reusable section (`💾`) to reuse across pages, clone pages across codes/locales/themes via **Copy**, and inspect added/removed/changed/moved blocks in **History → Compare**.

---

## Step 15: Generic Forms (`core.form`) & Click Tracking / A/B Experiments (`core.ab_test`)

Mount the optional public storefront routes separately from your admin firewall so visitors can submit forms and send click beacons without admin authentication:

```yaml
# config/routes/liveux_page_builder_public.yaml
liveux_page_builder_public:
    resource: '@PageBuilderBundle/config/routes_public.php'
    prefix: /_liveux-pb
```

- **Handling Forms:** Subscribe to `LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent` (`$event->formName`, `$event->data`, `$event->markHandled(...)`, `$event->addError(...)`).
- **Click Tracking & A/B Attribution:** Every storefront click inside a block emits a browser `liveux:pb:click` `CustomEvent` (including `experiment` & `variant` when inside `core.ab_test`). Set `liveux_page_builder.tracking.enabled: true` to also forward beacons to `BlockInteractionEvent` on the server.

---

## Step 16: Rate Limiting, Security & Production Checklist

For public forms (`core.form`) and click tracking beacons, you can optionally wire Symfony `RateLimiter` services (`composer require symfony/rate-limiter`):

```yaml
# config/packages/liveux_page_builder.yaml
liveux_page_builder:
    rate_limiters:
        form: 'limiter.pb_public_form'      # optional RateLimiterFactory service ID
        track: 'limiter.pb_public_track'    # optional RateLimiterFactory service ID
```

### Pre-Launch Checklist
1. **Run Diagnostics:** `php bin/console liveux:page-builder:doctor` — confirms storage, cache pool, timezone, and every block schema.
2. **Audit Every Page:** `php bin/console liveux:page-builder:audit` — aim for `100/100` (no missing alt text, broken links, or invalid schedules).
3. **Keep `allow_raw_html: false`** unless trusted super-admins strictly require raw embeds (`raw_html_role: ROLE_SUPER_ADMIN`).
4. **Set `timezone` explicitly** if your editors work in a different timezone than PHP's default (`UTC`).
5. **Enable a tag-aware cache pool** (`cache_pool: app.page_builder`) for instant cache invalidation via `PageBuilderCacheInvalidator`.

---

## CLI Commands Quick Reference

| Command | Description |
|---|---|
| `liveux:page-builder:doctor` | Validates installation, storage, timezone, bridges, and all block schemas. |
| `liveux:page-builder:audit` | Audits all stored pages and displays health scores (`0–100`) and issues. |
| `liveux:page-builder:blocks` | Lists all registered core and custom `#[AsPageBlock]` blocks. |
| `liveux:page-builder:export <code>` | Exports a page (blocks + SEO meta) to JSON. |
| `liveux:page-builder:import <file> [--key=<code>]` | Safely imports and sanitizes a JSON page file. |
| `liveux:page-builder:publish-scheduled` | Promotes due scheduled drafts to permanent published revisions. |
| `liveux:page-builder:cache:clear` | Clears cached PageBuilder fragments (`--tag=...` optional). |

---

## Frequently Asked Questions & Troubleshooting

- **My page is saved in Studio, why is `{{ liveux_page('home') }}` empty on the storefront?**
  Saving updates the **Draft** only. Click **Publish** in the top bar so visitors see it (or generate a **Preview Link** to view the draft).
- **Drag-and-drop or settings inputs do not react in Studio.**
  Make sure all three Stimulus controllers (`liveux--page-builder--canvas`, `liveux--page-builder--entity-picker`, `liveux--page-builder--hierarchy-sorter`) are registered in `assets/stimulus_bootstrap.js` and `importmap.php`.
- **My Hero Slider or Countdown does not animate on the public storefront.**
  Include both `@liveux/page-builder-bundle/styles/page-builder-frontend.css` and `@liveux/page-builder-bundle/frontend/page-builder-frontend.js` (`defer`) in your public layout.
- **How do I test without a database?**
  Simply omit Doctrine DBAL or set `storage.driver: json` — pages are stored atomically in `var/page-builder/*.json`.
