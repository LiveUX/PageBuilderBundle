<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\PageKey;

/**
 * Maps a page to the storefront URL where it is displayed, so the Studio can generate
 * shareable draft preview links. Return null when a page has no public URL.
 *
 * The default implementation uses `liveux_page_builder.preview.url_patterns`; apps with custom
 * routing (e.g. campaign slugs) can alias their own implementation.
 */
interface PreviewUrlResolverInterface
{
    /**
     * @return string|null absolute URL or root-relative path (e.g. "/campaign/summer"); the
     *                     `pb_preview` token query parameter is appended by the bundle
     */
    public function resolvePageUrl(PageKey $key): ?string;
}
