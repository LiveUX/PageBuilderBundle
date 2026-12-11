<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="../images/banner-dark.png">
    <source media="(prefers-color-scheme: light)" srcset="../images/banner-light.png">
    <img src="../images/banner-light.png" alt="LiveUX PageBuilderBundle — Visual Page Builder & Hierarchy Sorter for Symfony UX" width="100%">
  </picture>
</p>

# LiveUX PageBuilderBundle — Sıfırdan Adım Adım Kurulum & Kullanım Rehberi (TR)

Bu rehber **hiçbir ön bilgi gerektirmez** (Symfony UX LiveComponent bilmeseniz bile). 5. adımın sonunda yepyeni, bomboş bir Symfony 6.4 / 7.2 / 8.x projesinde **Tailwind, Bootstrap, veritabanı veya özel bir admin paneli olmadan** görsel sayfa düzenleyiciyi açıp ilk sayfanızı canlı yayınlayacaksınız.

> **Kurmadan önce denemek ister misiniz?** Sıfır backend gerektiren [İnteraktif HTML Playground](../index.html) demosunu doğrudan tarayıcınızda açabilirsiniz.

---

## Temel Kavramlar Sözlüğü (Hiç Bilmeyenler İçin)

Rehberde karşınıza çıkacak 6 temel kavramın en sade açıklaması:

| Kavram | Sade Açıklaması |
|---|---|
| **PageKey (`code`, `locale`, `theme`)** | Bir sayfanın benzersiz kimliğidir; örneğin `tr` dilinde `standart` temadaki `home` sayfası (`home::tr::standart::default`). |
| **Blok (`#[AsPageBlock]`)** | Sayfadaki her bir bölüm parçasıdır (Hero Slider, SSS akordeonu, CTA bandı veya kendi yazdığınız ürün vitrini gibi). |
| **Slot (`SlotContainerInterface`)** | Bir düzen bloğunun içindeki alt alanlardır (`core.columns` içindeki Sol/Sağ sütun veya `core.ab_test` içindeki Varyant A/B gibi). |
| **Taslak (Draft) / Yayında (Published)** | Editörler özel **Taslak** üzerinde çalışır; ziyaretçiler yalnızca **Yayınla** dediğinizde (veya **Zamanlanmış** tarih geldiğinde) yeni sürümü görür. |
| **Revizyon (Revision)** | Her yayınlamada otomatik alınan yedektir; sürümler arasındaki farkı (**Diff**) görebilir ve tek tıkla geri dönebilirsiniz. |
| **PageAuditor** | Sayfanıza `0–100` arası sağlık puanı veren yerleşik denetçidir; eksik görsel `alt` metni, kırık link veya hatalı tarihleri yakalayıp tek tıkla düzeltir (**Auto-Fix**). |

---

## PageBuilder Nasıl Çalışır? (Büyük Resim)

Sistem iki basit parçadan oluşur:
1. **Tasarım Tarafı (Stüdyo / Editör):** Yönetici `/admin/page-builder` adresini açar, bir sayfa kodu seçer (`home`, `hakkimizda`, `kampanya_yaz`), blokları sürükleyip düzenler, **Taslak** kaydeder ve **Yayınla** butonuna basar.
2. **Vitrin Tarafı (Web Siteniz):** Herhangi bir Twig şablonuna tek satır yazarsınız: `{{ liveux_page('home') }}`. Bundle yayınlanmış blokları otomatik olarak basar.

---

## Adım 1: Temiz Bir Symfony 8.2 Projesine Kurulum

```bash
composer require liveux/page-builder-bundle symfony/asset-mapper symfony/asset
```

`config/bundles.php` içinde bundle'ın kayıtlı olduğunu doğrulayın (Symfony Flex otomatik ekler):

```php
// config/bundles.php
return [
    // ...
    LiveUX\PageBuilderBundle\PageBuilderBundle::class => ['all' => true],
];
```

Kurulumun sağlıklı olduğunu tek komutla kontrol edebilirsiniz:

```bash
php bin/console liveux:page-builder:doctor
```

---

## Adım 2: Sayfalar Nerede Saklansın? (Veritabanısız JSON vs. Veritabanı)

`config/packages/liveux_page_builder.yaml` dosyasını oluşturun:

### Seçenek A — Veritabanısız Hızlı Başlangıç (`var/page-builder/*.json`)
Projede Doctrine DBAL kurulu değilse bundle **otomatik olarak** JSON dosya depolamasına geçer. İsterseniz açıkça da belirtebilirsiniz:

```yaml
# config/packages/liveux_page_builder.yaml
liveux_page_builder:
    ui_preset: default
    storage:
        driver: json
        json_dir: '%kernel.project_dir%/var/page-builder'
```

### Seçenek B — Veritabanı (Doctrine DBAL — Sıfır ORM Entity Zorunluluğu)
MySQL, PostgreSQL veya SQLite kullanan üretim projeleri için (`composer require doctrine/dbal doctrine/doctrine-bundle`):

```yaml
# config/packages/liveux_page_builder.yaml
liveux_page_builder:
    ui_preset: default # default | tailwind | bootstrap5 | custom
    max_slot_depth: 2
    storage:
        driver: doctrine_dbal
        table_prefix: liveux_pb_
        auto_create_tables: true # liveux_pb_pages, liveux_pb_revisions ve liveux_pb_references tablolarını otomatik oluşturur
    security:
        editor_role: ROLE_ADMIN
        raw_html_role: ROLE_SUPER_ADMIN
        allow_raw_html: false
```

---

## Adım 3: Stimulus Controller'larını Tanıtın (AssetMapper veya Webpack Encore)

### Seçenek A — AssetMapper (Build Gerektirmez)

`importmap.php` dosyasına şu satırları ekleyin:

```php
// importmap.php
return [
    // ... mevcut satırlar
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

Ardından `assets/stimulus_bootstrap.js` içinde controller'ları kaydedin (veya `assets/controllers.json` üzerinden etkinleştirin):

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

### Seçenek B — Webpack Encore (`@symfony/webpack-encore` + `@symfony/stimulus-bridge`)

1. `package.json` dosyanıza bundle'ın `assets` paketini ekleyip kurun:
   ```json
   "devDependencies": {
       "@liveux/page-builder-bundle": "file:vendor/liveux/page-builder-bundle/assets"
   }
   ```
   Ardından `npm install` (veya `yarn install`) çalıştırın.
2. `assets/controllers.json` içinde 3 controller'ı etkinleştirin (`@symfony/stimulus-bridge` bunları otomatik olarak `liveux--page-builder--canvas`, `liveux--page-builder--entity-picker` ve `liveux--page-builder--hierarchy-sorter` olarak kaydeder):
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
3. Vitrin çalışma zamanını ve CSS dosyalarını Webpack giriş dosyanıza ekleyin:
   ```js
   // Vitrin girişi (assets/app.js)
   import '@liveux/page-builder-bundle/styles/page-builder-frontend.css';
   import '@liveux/page-builder-bundle/frontend/page-builder-frontend.js';

   // Stüdyo / admin girişi (veya hazır Stüdyo kullanıyorsanız app.js)
   import '@liveux/page-builder-bundle/styles/page-builder.css';
   ```
   Hazır Stüdyo şablonu (`@LiveUXPageBuilder/studio/layout.html.twig`), AssetMapper kurulu değilse Webpack Encore'u otomatik algılar ve `encore_entry_link_tags('app')` / `encore_entry_script_tags('app')` çağrılarını üretir.

> **Performans İpucu:** Büyük projelerde vitrine 0 KB editör JS'i göndermek için bu üç controller'ı `app.js` yerine yalnızca admin giriş noktanızda (`assets/panel.js`) tembel (lazy) yükleyebilirsiniz.

---

## Adım 4: Görsel Tasarım Ekranını Açma (2 Farklı Yol)

### Yol A — Hazır Stüdyo Rotaları (En Kolay — Sadece 3 Satır YAML!)
Hiç Controller veya admin şablonu yazmadan `config/routes/liveux_page_builder.yaml` dosyasını oluşturun:

```yaml
# config/routes/liveux_page_builder.yaml
liveux_page_builder:
    resource: '@PageBuilderBundle/config/routes.php'
    prefix: /admin/page-builder
```

Bu 3 satır size anında 3 hazır ekran kazandırır:
- `GET /admin/page-builder/` — **Sayfa Yönetim Paneli** (mevcut sayfaları listeler, yeni sayfa kodu oluşturur)
- `GET /admin/page-builder/edit/{code}` — **Görsel Sayfa Düzenleyici** (örn: `/admin/page-builder/edit/home`)
- `GET /admin/page-builder/hierarchy/{provider}` — **Görsel Kategori / Hiyerarşi Sıralayıcı**

### Yol B — Kendi Admin Panelinizin (veya EasyAdmin) İçine Gömme
Zaten kendi admin tasarımınız (`admin_base.html.twig`) varsa Stüdyo rotalarını eklemenize gerek yoktur. Kendi admin Twig şablonunuzda LiveComponent'i doğrudan çağırın:

```twig
{# templates/panel/sayfa_duzenle.html.twig #}
{% extends 'panel/admin_base.html.twig' %}

{% block stylesheets %}
    {{ parent() }}
    <link rel="stylesheet" href="{{ asset('@liveux/page-builder-bundle/styles/page-builder.css') }}">
{% endblock %}

{% block body %}
    <twig:LiveUX:PageBuilder:Editor page="home" locale="tr" theme="default" />
{% endblock %}
```

---

## Adım 5: Tasarladığınız Sayfayı Vitrinde Gösterme

Normal bir Symfony Controller oluşturun (ör. Anasayfa `/` veya kampanya sayfası `/kampanya/{slug}`):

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

`templates/home.html.twig` içinde yayınlanan sayfayı basın:

```twig
<!DOCTYPE html>
<html lang="tr">
<head>
    <link rel="stylesheet" href="{{ asset('@liveux/page-builder-bundle/styles/page-builder-frontend.css') }}">
    <script defer src="{{ asset('@liveux/page-builder-bundle/frontend/page-builder-frontend.js') }}"></script>
</head>
<body class="pb-root">
    <main style="max-width: 1120px; margin: 24px auto; padding: 0 16px;">
        {% if liveux_page_exists('home') %}
            {{ liveux_page('home') }}
        {% else %}
            <p>Henüz anasayfa yayınlanmadı. Tasarlamak için <a href="/admin/page-builder">/admin/page-builder</a> adresine gidin!</p>
        {% endif %}
    </main>
</body>
</html>
```

Şimdi `/admin/page-builder` adresini açın, `home` sayfasına girin, soldan blok ekleyin, sağdaki çekmeceden metni düzenleyip **Yayınla** butonuna basın ve `/` sayfasını yenileyin — tasarımınız anında canlıda!

---

## Adım 6: Güvenlik ve Çoklu Firewall Ayarı

- **Tek firewall (`main`) kullanan projeler:** `config/packages/security.yaml` içinde `access_control` ekleyin:
  ```yaml
  access_control:
      - { path: ^/admin/page-builder, roles: ROLE_ADMIN }
      - { path: ^/_components/LiveUX:PageBuilder, roles: ROLE_ADMIN }
  ```
- **Ayrı `panel` / `admin` firewall'ı kullanan projeler (ÇOK ÖNEMLİ!):**
  Admin firewall'ınızın `pattern` regex'i `_components/LiveUX:PageBuilder` yolunu da kapsamalıdır; aksi halde LiveComponent AJAX istekleri `main` firewall'ına düşer ve kullanıcıyı site giriş sayfasına yönlendirir:
  ```yaml
  firewalls:
      panel:
          pattern: ^/(panel|_components/(Panel|LiveUX:PageBuilder))
  ```

---

## Adım 7: Kendi Özel Bloğunuzu Yazma (`#[AsPageBlock]`)

Hiç YAML kaydı veya manuel ayar formu yazmadan tek bir PHP sınıfı ve Twig şablonuyla yeni blok ekleyebilirsiniz:

```php
// src/PageBuilder/Block/SonYazilarBlock.php
namespace App\PageBuilder\Block;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;

#[AsPageBlock(
    type: 'app.son_yazilar',
    label: 'Son Blog Yazıları',
    group: 'İçerik',
    description: 'En son yayınlanan makaleleri listeler.',
)]
final class SonYazilarBlock extends AbstractPageBlock
{
    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Bölüm Başlığı', 'Son Yazılar', true)
            ->addNumber('limit', 'Yazı Adedi', 4, 1, 12);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        // Repository'den yazıları burada çekebilirsiniz (N+1 önlemek için BatchableBlockInterface uygulayın)
        $data['posts'] = [];

        return $data;
    }

    public function getTemplate(BlockContext $context): ?string
    {
        return 'page_builder/blocks/son_yazilar.html.twig';
    }
}
```

Bu sınıfı oluşturduğunuz anda blok kütüphanesinde görünür ve sağdaki ayar çekmecesi `BlockSchema` üzerinden otomatik oluşur.

---

## Adım 8: Görsel Kategori / Hiyerarşi Sıralayıcı (`#[AsHierarchyProvider]`)

Kategori, menü veya albüm ağaçlarını sürükle-bırak sıralamak için:
1. `LiveUX\PageBuilderBundle\Contract\HierarchyProviderInterface` arayüzünü uygulayın.
2. Sınıfınıza `#[AsHierarchyProvider(alias: 'categories', label: 'Ana Kategoriler', supportsCoverEdit: true)]` ekleyin.
3. `/admin/page-builder/hierarchy/categories` adresine gidin veya kendi panelinizde `<twig:LiveUX:PageBuilder:HierarchySorter provider="categories" />` bileşenini kullanın.

---

## Adım 9: CLI Komutları ve Sorun Giderme

| Komut | Ne İşe Yarar? |
| :--- | :--- |
| `php bin/console liveux:page-builder:doctor` | Storage, tema/görsel çözümleyici, kayıtlı blok ve köprüleri denetler |
| `php bin/console liveux:page-builder:blocks` | Tüm kayıtlı `#[AsPageBlock]` bloklarını tablo halinde listeler |
| `php bin/console liveux:page-builder:audit` | Tüm sayfalarda kırık referans, zamanlama ve güvenlik denetimi yapar |
| `php bin/console liveux:page-builder:export home` | Bir sayfayı JSON olarak dışa aktarır |
| `php bin/console liveux:page-builder:import sayfa.json --publish` | JSON dosyasını taslağa aktarır (opsiyonel yayınlar) |
| `php bin/console liveux:page-builder:publish-scheduled` | Zamanı gelmiş planlı yayınları kalıcı revizyona dönüştürür (cron/zamanlayıcı) |
| `php bin/console liveux:page-builder:cache:clear [--tag=urunler]` | Önbelleğe alınmış blok parçalarını temizler (etiket destekli `cache_pool` gerekir) |

`doctor` artık kayıtlı her bloğun şemasını da kurar; hatalı bir `getSchema()` editörü çökertmek yerine CI'da yakalanır.

---

## Adım 10: Hazır Core Bloklar (Hiçbir Uygulama Entity'si Gerekmez)

Aşağıdaki blokların hepsi her Symfony projesinde kutudan çıktığı gibi çalışır; ürün, kategori veya veritabanı tablosu gerektirmez.

| Blok | Tip | Öne Çıkanlar |
| :--- | :--- | :--- |
| Hero Slider | `core.hero_slider` | Çoklu slayt, mobil görsel, otomatik geçiş, LCP optimizasyonu |
| Görsel Banner | `core.image_banner` | Tıklanabilir tek banner, opsiyonel mobil görsel, en-boy oranı seçenekleri |
| Duyuru Şeridi | `core.announcement` | İnce bilgi şeridi, opsiyonel link, kapatılabilir |
| Geri Sayım | `core.countdown` | Canlı sayaç; süre dolunca otomatik gizlenir (veya mesaj gösterir) |
| Harekete Geçirici (CTA) | `core.cta` | Başlık, metin ve ana buton |
| Özellik / Güven Izgarası | `core.feature_grid` | İkon + başlık + metin: avantajlar, hizmetler veya "ücretsiz kargo / güvenli ödeme" şeridi |
| Müşteri Yorumları | `core.testimonials` | Yıldızlı, avatarlı yorum kartları |
| Logo Bulutu | `core.logo_cloud` | Partner/müşteri logoları, gri tondan renkliye hover |
| SSS Akordiyon | `core.faq` | JavaScript'siz `<details>` akordiyon + opsiyonel schema.org FAQPage verisi (sayfa başına bir kez). Not: Google 2023'ten beri SSS zengin sonuçlarını ağırlıklı olarak resmi kurum/sağlık sitelerinde gösteriyor; veri diğer arama motorları için geçerliliğini koruyor |
| Video | `core.video` | YouTube / Vimeo / MP4; tıklayınca yüklenen kapak (oynatılana kadar player script'i veya çerez yok) |
| Zengin Metin | `core.rich_text` | Temizlenmiş HTML içerik |
| Sütunlar | `core.columns` | İç içe bloklu 2 veya 3 sütun |
| Boşluk / Ayraç | `core.spacer` | Dikey boşluk ve opsiyonel çizgi |
| İletişim / Özel Form | `core.form` | Yapılandırılabilir alanlar, CSRF + honeypot koruması, AJAX gönderim, `PageFormSubmittedEvent` olayı |
| A/B Test Deneyi | `core.ab_test` | Stüdyo'da yan yana Varyant A ve B slotları; vitrinde çerez tabanlı kalıcı varyant dağıtımı |
| Özel HTML | `core.raw_html` | Varsayılan olarak temizlenir; ham mod yalnızca `allow_raw_html` + `PB_RAW_HTML` yetkisiyle |
| Navigasyon Menüsü *(opsiyonel)* | `core.navigation` | `liveux/menu-builder-bundle` kuruluysa otomatik eklenir; satır içi hızlı menü oluşturma, gömülü modal düzenleyici, `PageBuilderMenuSource` ve `MissingMenuAuditRule` içerir (`menu_builder.allowed_menus`, `menu_builder.editor_url_pattern`) |

Tüm core bloklar `--pb-*` CSS değişkenlerini (Tailwind/Shadcn renklerinizi miras alır), mantıksal CSS özelliklerini (RTL uyumlu) ve slider, geri sayım ve video için paketin CSP uyumlu `page-builder-frontend.js` dosyasını kullanır.

---

## Adım 11: Kendi Verileriniz İçin Aranabilir Seçici (Entity Picker)

Bloklar *sizin* verinize işaret eden bir alan tanımlayabilir:

```php
BlockSchema::create()->addEntityPicker('postIds', 'Öne Çıkan Yazılar', refType: 'post', multiple: true);
```

Başka hiçbir şey yapmazsanız editör düz bir ID metin alanı gösterir. Bunu canlı arama yapılan bir seçiciye dönüştürmek için tek bir arayüz uygulayın (otomatik tanınır, YAML gerekmez):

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

Değer virgülle ayrılmış ID metni olarak saklanır (`"3,7,12"`). Bloğunuzun `resolve()` metodunda güvenle okumak için `EntityPickerRegistry::sanitizeIds($data['postIds'])` kullanın. Silinmiş ID'ler editörde ⚠ uyarı etiketi olarak görünür.

---

## Adım 12: Parça Önbellekleme ve Anında Temizleme

1. Paketi etiket destekli bir önbellek havuzuna yönlendirin:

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

2. Ağır blokları `CacheableBlockInterface` ile önbelleğe alınabilir yapın (`isCacheable()`, `getCacheTtl()`, `getCacheTags()`). Kullanıcıya özel çıktılar için (ör. giriş yapmış üye fiyatları) `isCacheable()` içinden `false` döndürün.
3. Veriniz değiştiğinde ilgili etiketleri temizleyin:

```php
public function __construct(private readonly PageBuilderCacheInvalidator $invalidator) {}

// bir yazı kaydedildikten sonra:
$this->invalidator->invalidateTags(['posts']);
```

Studio'da bir bloğu düzenlemek hiçbir zaman manuel temizleme gerektirmez; önbellek anahtarı bloğun içeriğini de kapsar.

### Ziyaretçi grubuna göre farklı HTML (müşteri grubu, para birimi, dil)

Bir bloğun çıktısı *kimin* baktığına bağlıysa (ör. B2B fiyat grupları), giriş yapmış kullanıcılar için önbelleği kapatmayın. Bunun yerine `CacheVaryingBlockInterface` uygulayın; her varyant için ayrı bir parça önbelleğe alınır:

```php
final class FiyatListesiBlock extends AbstractPageBlock implements CacheVaryingBlockInterface
{
    public function getCacheVaryKey(BlockContext $context): string
    {
        return 'grup:' . ($this->security->getUser()?->getMusteriGrupId() ?? 'misafir');
    }
    // + isCacheable(), getCacheTtl(), getCacheTags()
}
```

Varyant sayısını küçük tutun. Kullanıcı ID'si gibi kişiye özel bir değer asla döndürmeyin.

---

## Adım 13: Editörlerinizin Saat Dilimi

Studio'daki tarih alanları (blok zamanlaması, geri sayım bitişi) saat dilimi bilgisi taşımaz. Bu tarihler `liveux_page_builder.timezone` ayarına göre yorumlanır; ayar verilmezse PHP'nin `date.timezone` değeri kullanılır. Sunucunuzda PHP UTC çalışıyor ama ekibiniz başka bir saat diliminde çalışıyorsa bunu açıkça ayarlayın; aksi halde kampanyalar saatlerce erken ya da geç başlar ve biter:

```yaml
liveux_page_builder:
    timezone: Europe/Istanbul
```

Etkin değeri `php bin/console liveux:page-builder:doctor` gösterir.

---

## Adım 14: Sayfa SEO, Zamanlanmış Yayın, Önizleme Linki, Kayıtlı Bölümler ve Revizyon Farkı

- **Sayfa SEO ve Open Graph:** Stüdyo'daki **SEO** panelinden Başlık, Açıklama, `og:image` ve `noindex` ayarlarını girip şablonunuzda basın:
  ```twig
  {% set meta = liveux_page_meta('home') %}
  <title>{{ meta.title|default('Sitem') }}</title>
  {{ liveux_page_head('home') }}
  ```
- **Zamanlanmış Yayın:** **Zamanla** panelinden ileri bir tarih seçin; taslak dondurulur ve zamanı geldiğinde ziyaretçilere otomatik gösterilir. Kalıcı revizyon kaydı ve `PagePublishedEvent` için cron ile `php bin/console liveux:page-builder:publish-scheduled` çalıştırabilirsiniz.
- **Paylaşılabilir Taslak Önizleme Linki:** `liveux_page_builder.preview.url_patterns` ayarı ekleyin (veya `PreviewUrlResolverInterface` uygulayın):
  ```yaml
  liveux_page_builder:
      preview:
          url_patterns:
              home: '/'
              '*': '/sayfa/{code}'
          ttl_seconds: 3600
  ```
  Stüdyo'daki **Önizleme Linki** butonu imzalı `?pb_preview=...` linki üretir; `liveux_page()` taslağı otomatik gösterir ve `Cache-Control: no-store, private` + `X-Robots-Tag: noindex, nofollow` başlıklarını ekler.
- **Kayıtlı Bölümler, Sayfa Kopyalama ve Revizyon Karşılaştırma:** Herhangi bir bloğu `💾` ile kayıtlı bölüm olarak saklayın, **Kopyala** ile sayfayı başka kod/dil/temaya çoğaltın ve **Geçmiş → Karşılaştır** ile blok düzeyinde eklenen/silinen/değişen alanları görün.

---

## Adım 15: Genel Formlar (`core.form`) ve Tıklama İzleme / A/B Testleri (`core.ab_test`)

Ziyaretçilerin admin oturumu olmadan form gönderebilmesi ve tıklama sinyali iletebilmesi için herkese açık rotaları admin firewall'ı dışında ayrı bir önekle bağlayın:

```yaml
# config/routes/liveux_page_builder_public.yaml
liveux_page_builder_public:
    resource: '@PageBuilderBundle/config/routes_public.php'
    prefix: /_liveux-pb
```

- **Formları İşleme:** `LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent` olayını dinleyerek veritabanına kaydetme veya e-posta gönderimi yapabilirsiniz.
- **Tıklama İzleme ve A/B Ölçümü:** Vitrindeki blok tıklamaları tarayıcıda `liveux:pb:click` `CustomEvent`'ini tetikler (`core.ab_test` içindeyse `experiment` ve `variant` bilgisiyle). Sunucuda `BlockInteractionEvent` almak için `liveux_page_builder.tracking.enabled: true` yapmanız yeterlidir.

---

## Adım 16: Hız Sınırlama (Rate Limiting), Güvenlik ve Canlıya Alma Kontrol Listesi

Herkese açık formlar (`core.form`) ve tıklama sinyalleri için isteğe bağlı Symfony `RateLimiter` servisleri bağlayabilirsiniz (`composer require symfony/rate-limiter`):

```yaml
# config/packages/liveux_page_builder.yaml
liveux_page_builder:
    rate_limiters:
        form: 'limiter.pb_public_form'      # isteğe bağlı RateLimiterFactory servis kimliği
        track: 'limiter.pb_public_track'    # isteğe bağlı RateLimiterFactory servis kimliği
```

### Canlıya Alma Kontrol Listesi
1. **Tanı Komutunu Çalıştırın:** `php bin/console liveux:page-builder:doctor` — depolama, önbellek, saat dilimi ve tüm blok şemalarını doğrular.
2. **Sayfaları Denetleyin:** `php bin/console liveux:page-builder:audit` — `100/100` skorunu hedefleyin (eksik `alt` metni, kırık bağlantı veya hatalı tarih kalmasın).
3. **`allow_raw_html: false` tutun:** Yalnızca güvenilir süper yöneticilerin ham HTML/embed eklemesi gerekiyorsa açın (`raw_html_role: ROLE_SUPER_ADMIN`).
4. **Saat dilimini (`timezone`) açıkça tanımlayın:** Sunucu `UTC` çalışıyorsa ve editörleriniz örneğin `Europe/Istanbul` saatindeyse mutlaka belirtin.
5. **Etiket destekli önbellek havuzu kullanın:** `PageBuilderCacheInvalidator` ile ürün/içerik güncellendiğinde ilgili bloklar anında yenilenir.

---

## CLI Komutları Hızlı Başvuru

| Komut | Açıklama |
|---|---|
| `liveux:page-builder:doctor` | Kurulumu, depolamayı, saat dilimini, köprüleri ve tüm blok şemalarını doğrular. |
| `liveux:page-builder:audit` | Kayıtlı tüm sayfaları tarar, sağlık puanını (`0–100`) ve uyarıları listeler. |
| `liveux:page-builder:blocks` | Kayıtlı tüm çekirdek ve özel `#[AsPageBlock]` bloklarını listeler. |
| `liveux:page-builder:export <code>` | Bir sayfayı (bloklar + SEO meta) taşınabilir JSON olarak dışa aktarır. |
| `liveux:page-builder:import <file> [--key=<code>]` | JSON sayfa dosyasını boyut, derinlik ve güvenlik kontrolleriyle içe aktarır. |
| `liveux:page-builder:publish-scheduled` | Zamanı gelmiş zamanlanmış taslakları kalıcı yayınlanmış revizyona terfi ettirir. |
| `liveux:page-builder:cache:clear` | Önbellekteki PageBuilder parçalarını temizler (`--tag=...` destekler). |

---

## Sık Sorulan Sorular ve Sorun Giderme

- **Stüdyo'da kaydettim ama vitrinde `{{ liveux_page('home') }}` boş görünüyor?**
  **Taslak Kaydet** yalnızca taslağı günceller. Ziyaretçilerin görebilmesi için üst çubuktan **Yayınla** butonuna basın (veya taslağı görmek için **Önizleme Linki** oluşturun).
- **Stüdyo'da sürükle-bırak veya alan güncellemeleri çalışmıyor.**
  Üç Stimulus controller'ın (`liveux--page-builder--canvas`, `liveux--page-builder--entity-picker`, `liveux--page-builder--hierarchy-sorter`) `assets/stimulus_bootstrap.js` ve `importmap.php` içinde kayıtlı olduğundan emin olun.
- **Vitrinde Hero Slider veya Geri Sayım çalışmıyor.**
  Herkese açık temel şablonunuzda `@liveux/page-builder-bundle/styles/page-builder-frontend.css` ve `@liveux/page-builder-bundle/frontend/page-builder-frontend.js` (`defer`) dosyalarını yüklediğinizden emin olun.
- **Veritabanı kurmadan deneyebilir miyim?**
  Evet! Doctrine DBAL yoksa veya `storage.driver: json` seçerseniz sayfalar `var/page-builder/*.json` altında güvenle saklanır.
