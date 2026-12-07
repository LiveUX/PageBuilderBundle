<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Twig;

use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\UiTranslator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PageBuilderExtension extends AbstractExtension
{
    private readonly UiTranslator $ui;
    private readonly PreviewContext $preview;

    public function __construct(
        private readonly PageManager $pageManager,
        private readonly PageRenderer $pageRenderer,
        private readonly ImageUrlResolverInterface $imageUrlResolver,
        ?UiTranslator $ui = null,
        ?PreviewContext $preview = null,
        private readonly ?RequestStack $requestStack = null,
        private readonly ?UrlGeneratorInterface $urlGenerator = null,
        private readonly bool $trackingEnabled = false,
        private readonly string $trackingEndpoint = '',
    ) {
        $this->ui = $ui ?? new UiTranslator();
        $this->preview = $preview ?? new PreviewContext();
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('liveux_page', [$this, 'renderPage'], ['is_safe' => ['html']]),
            new TwigFunction('liveux_page_exists', [$this, 'hasPublishedPage']),
            new TwigFunction('liveux_page_meta', [$this, 'getPageMeta']),
            new TwigFunction('liveux_page_head', [$this, 'renderHead'], ['is_safe' => ['html']]),
            new TwigFunction('liveux_is_preview', [$this, 'isPreview']),
            new TwigFunction('pb_image_url', [$this, 'resolveImageUrl']),
            new TwigFunction('pb_trans', [$this, 'translate']),
            new TwigFunction('pb_block_label', [$this, 'translateBlockLabel']),
            new TwigFunction('pb_group_label', [$this, 'translateGroupLabel']),
        ];
    }

    /**
     * Renders the live version of a page. A valid `?pb_preview=` token on the request renders the
     * saved draft instead (no controller changes needed); a due scheduled version is served on time.
     *
     * @param array<string, mixed> $requestContext
     */
    public function renderPage(
        string $code,
        string $locale = 'default',
        string $theme = 'default',
        string $channel = 'default',
        bool $previewDraft = false,
        array $requestContext = [],
    ): string {
        $key = $this->makeKey($code, $locale, $theme, $channel);
        if ($key === null) {
            return '';
        }
        $doc = $this->pageManager->load($key);
        if ($doc === null) {
            return '';
        }

        $isPreview = $previewDraft || $this->preview->isPreview($key);
        $blocks = $isPreview ? $doc->draftBlocks : ($doc->effectivePublishedBlocks() ?? []);
        if ($blocks === []) {
            return '';
        }

        $html = $this->pageRenderer->renderBlocks(
            pageKey: $key,
            blocks: $blocks,
            isEditor: false,
            isPreview: $isPreview,
            requestContext: $requestContext,
        );

        if ($html === '') {
            return '';
        }

        return $this->renderPageMarker($key, $isPreview) . $html;
    }

    public function hasPublishedPage(
        string $code,
        string $locale = 'default',
        string $theme = 'default',
        string $channel = 'default',
    ): bool {
        $key = $this->makeKey($code, $locale, $theme, $channel);
        if ($key === null) {
            return false;
        }
        $doc = $this->pageManager->load($key);
        if ($doc === null) {
            return false;
        }

        return $this->preview->isPreview($key) ? $doc->draftBlocks !== [] : $doc->hasLiveContent();
    }

    public function isPreview(string $code, string $locale = 'default', string $theme = 'default', string $channel = 'default'): bool
    {
        $key = $this->makeKey($code, $locale, $theme, $channel);

        return $key !== null && $this->preview->isPreview($key);
    }

    /**
     * Page SEO settings for the version a visitor sees: {title, description, ogImage, noindex}.
     * Use in layouts, e.g. {% block title %}{{ liveux_page_meta('home').title|default('My Shop') }}{% endblock %}
     *
     * @return array<string, mixed>
     */
    public function getPageMeta(string $code, string $locale = 'default', string $theme = 'default', string $channel = 'default'): array
    {
        $key = $this->makeKey($code, $locale, $theme, $channel);
        if ($key === null) {
            return [];
        }
        $doc = $this->pageManager->load($key);

        return $this->resolveMeta($key, $doc);
    }

    /**
     * Outputs description, robots, Open Graph and Twitter tags for the page (place inside <head>).
     */
    public function renderHead(string $code, string $locale = 'default', string $theme = 'default', string $channel = 'default'): string
    {
        $key = $this->makeKey($code, $locale, $theme, $channel);
        if ($key === null) {
            return $this->metaTag('name', 'robots', 'noindex, nofollow');
        }
        $doc = $this->pageManager->load($key);
        $isPreview = $this->preview->isPreview($key);
        if ($doc === null || (!$isPreview && $doc->effectivePublishedBlocks() === null)) {
            return '';
        }

        $meta = $this->resolveMeta($key, $doc);
        $tags = [];

        $title = is_string($meta['title'] ?? null) ? $meta['title'] : '';
        $description = is_string($meta['description'] ?? null) ? $meta['description'] : '';
        $image = is_string($meta['ogImage'] ?? null) ? $this->absoluteUrl($this->imageUrlResolver->resolve($meta['ogImage'])) : null;

        if ($description !== '') {
            $tags[] = $this->metaTag('name', 'description', $description);
        }
        if ($isPreview || ($meta['noindex'] ?? false) === true) {
            $tags[] = $this->metaTag('name', 'robots', 'noindex, nofollow');
        }
        if ($title !== '') {
            $tags[] = $this->metaTag('property', 'og:title', $title);
        }
        if ($description !== '') {
            $tags[] = $this->metaTag('property', 'og:description', $description);
        }
        $tags[] = $this->metaTag('property', 'og:type', 'website');
        $request = $this->requestStack?->getCurrentRequest();
        if ($request !== null) {
            $tags[] = $this->metaTag('property', 'og:url', $request->getSchemeAndHttpHost() . $request->getPathInfo());
        }
        if ($image !== null) {
            $tags[] = $this->metaTag('property', 'og:image', $image);
            $tags[] = $this->metaTag('name', 'twitter:card', 'summary_large_image');
        }

        return implode("\n", $tags);
    }

    public function resolveImageUrl(?string $path, ?string $preset = null): ?string
    {
        return $this->imageUrlResolver->resolve($path, $preset);
    }

    /**
     * Translates a PageBuilder UI key via LiveUXPageBuilderBundle domain when symfony/translation is active,
     * falling back cleanly to the provided English default in zero-translation skeletons.
     *
     * @param array<string, mixed> $parameters
     */
    public function translate(string $key, string $default, array $parameters = []): string
    {
        return $this->ui->trans($key, $default, $parameters);
    }

    public function translateBlockLabel(string $type, string $default): string
    {
        return $this->ui->blockLabel($type, $default);
    }

    public function translateGroupLabel(string $group): string
    {
        return $this->ui->groupLabel($group);
    }

    private function renderPageMarker(PageKey $key, bool $isPreview): string
    {
        $endpoint = !$isPreview ? $this->resolveTrackEndpoint() : '';
        $attrs = sprintf(
            'data-pb-page="%s"',
            htmlspecialchars($key->toString(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
        if ($endpoint !== '') {
            $attrs .= sprintf(
                ' data-pb-track-endpoint="%s"',
                htmlspecialchars($endpoint, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            );
        }

        return '<div hidden data-pb-page-config ' . $attrs . '></div>';
    }

    private function resolveTrackEndpoint(): string
    {
        if (!$this->trackingEnabled) {
            return '';
        }

        $configured = trim($this->trackingEndpoint);
        if ($configured !== '') {
            return $configured;
        }

        if ($this->urlGenerator === null) {
            return '';
        }

        try {
            return $this->urlGenerator->generate('liveux_page_builder_track');
        } catch (RoutingException) {
            return '';
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveMeta(PageKey $key, ?PageDocument $doc): array
    {
        if ($doc === null) {
            return [];
        }

        return $this->preview->isPreview($key) ? $doc->draftMeta : $doc->effectivePublishedMeta();
    }

    private function metaTag(string $attr, string $name, string $content): string
    {
        return sprintf(
            '<meta %s="%s" content="%s">',
            $attr,
            htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
    }

    private function makeKey(string $code, string $locale, string $theme, string $channel): ?PageKey
    {
        if (str_starts_with(trim($code), '__pb_')) {
            return null;
        }
        $safeCode = PageKey::sanitizeSegment($code, '', 64);
        if ($safeCode === '') {
            return null;
        }

        $key = new PageKey(
            code: $safeCode,
            locale: PageKey::sanitizeSegment($locale, 'default', 24),
            theme: PageKey::sanitizeSegment($theme, 'default', 48),
            channel: PageKey::sanitizeSegment($channel, 'default', 48),
        );

        return $key->isInternal() ? null : $key;
    }

    private function absoluteUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        if (preg_match('~^https?://~i', $url) === 1) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            $scheme = $this->requestStack?->getCurrentRequest()?->getScheme() ?? 'https';

            return $scheme . ':' . $url;
        }

        $request = $this->requestStack?->getCurrentRequest();

        return $request !== null ? $request->getSchemeAndHttpHost() . '/' . ltrim($url, '/') : $url;
    }
}
