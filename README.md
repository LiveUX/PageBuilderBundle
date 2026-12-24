<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/images/banner-dark.png">
    <source media="(prefers-color-scheme: light)" srcset="docs/images/banner-light.png">
    <img src="docs/images/banner-light.png" alt="LiveUX PageBuilderBundle — Visual Page Builder & Hierarchy Sorter for Symfony UX" width="100%">
  </picture>
</p>

<p align="center">
  <a href="https://liveux.github.io/PageBuilderBundle/"><img src="https://img.shields.io/badge/Live_Demo-Try_in_Browser_(Zero_Backend)-0EA5E9?style=for-the-badge&logo=googlechrome&logoColor=white" alt="Interactive Live Demo"></a>
  <a href="https://www.youtube.com/watch?v=V1rEFFZAdB8"><img src="https://img.shields.io/badge/YouTube-1080p_Showcase-FF0000?style=for-the-badge&logo=youtube&logoColor=white" alt="YouTube 1080p Showcase"></a>
  <a href="https://packagist.org/packages/liveux/page-builder-bundle"><img src="https://img.shields.io/packagist/v/liveux/page-builder-bundle?style=for-the-badge&logo=packagist&logoColor=white&label=Packagist&color=F28D1A" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/liveux/page-builder-bundle"><img src="https://img.shields.io/packagist/dt/liveux/page-builder-bundle?style=for-the-badge&logo=packagist&logoColor=white&label=Installs&color=2563EB" alt="Packagist Installs"></a>
  <a href="https://packagist.org/packages/liveux/page-builder-bundle"><img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.3+"></a>
  <a href="https://symfony.com"><img src="https://img.shields.io/badge/Symfony-6.4%20%7C%207.2%20%7C%208.x-000000?style=for-the-badge&logo=symfony&logoColor=white" alt="Symfony 6.4 / 7.2 / 8.x"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-10B981?style=for-the-badge" alt="MIT License"></a>
</p>

<h1 align="center">LiveUX PageBuilderBundle</h1>

<p align="center">
  <strong>Zero-entity-coupling Visual Page Builder &amp; Hierarchy Sorter for Symfony UX</strong><br />
  LiveComponent • Stimulus • AssetMapper • 16+ Core Blocks • Draft / Publish &amp; Revisions • PageAuditor • 12 Languages (RTL)
</p>

> **Interactive Live Demo (Zero Backend):** [https://liveux.github.io/PageBuilderBundle/](https://liveux.github.io/PageBuilderBundle/)

---

## Features

- **Visual Page Studio:** Built-in `/admin/page-builder` studio with drag-and-drop canvas, Layer Tree outline, and Desktop / Tablet / Mobile preview modes.
- **Zero Entity Coupling:** Works out of the box with `DoctrineDbalStorage` (auto-created tables), `JsonFileStorage` (zero-database mode), or `InMemoryStorage`.
- **16+ Built-In Core Blocks:** Hero Slider, Image Banner, Announcement, Countdown, CTA, Feature Grid, Testimonials, Logo Cloud, FAQ (+ JSON-LD), Video, Rich Text, Columns (nested slots), Spacer, Form, A/B Test, and HTML block.
- **Extensible `#[AsPageBlock]` System:** Create custom blocks with a single PHP attribute and declarative `BlockSchema` — settings UI is generated automatically.
- **Draft, Publish &amp; Revisions:** Safe draft editing, revision history with visual diff, 1-click rollback, scheduled publish, shareable draft preview links, saved sections, and page cloning.
- **Page-Level SEO &amp; Open Graph:** Manage `<title>`, meta description, `og:image`, and `noindex` per page via `liveux_page_meta()` and `liveux_page_head()`.
- **PageAuditor (`#[AsPageAuditRule]`):** Real-time and CLI page health checks (`0–100` score) with 1-click Auto-Fix.
- **Visual Hierarchy Sorter (`#[AsHierarchyProvider]`):** Reusable drill-down drag-and-drop tree sorter for categories, menus, or modules.
- **Searchable Entity Picker:** Plug in any domain model (`EntityPickerProviderInterface`) for live keyboard-navigable search and selection.
- **Performance &amp; Caching:** Built-in N+1 batch preloading (`BatchableBlockInterface`) and tag-aware fragment caching (`CacheableBlockInterface` / `CacheVaryingBlockInterface`).
- **LiveUX Ecosystem Bridges:** Optional two-way integrations with `liveux/file-manager-bundle` and `liveux/menu-builder-bundle`.
- **12 Built-In Languages:** `ar` (RTL), `de`, `en`, `es`, `fr`, `it`, `ja`, `nl`, `pl`, `pt`, `tr`, `zh_CN`.

---

## Installation

```bash
composer require liveux/page-builder-bundle
```

---

## Documentation

- **[English Guide](docs/en/README.md)**
- **[Türkçe Rehber](docs/tr/README.md)**
- **[Interactive HTML Demo](docs/index.html)**

## License

Released under the [MIT License](LICENSE).
