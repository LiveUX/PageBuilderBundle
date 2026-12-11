<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Preview;

use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;
use WeakMap;

/**
 * Detects a valid `?pb_preview=<token>` on the current request for a given page.
 *
 * Any template using liveux_page() therefore supports draft preview links with zero controller
 * changes. Responses that rendered a draft are marked so PreviewResponseListener can forbid
 * caching and indexing.
 */
final class PreviewContext implements ResetInterface
{
    public const string QUERY_PARAM = 'pb_preview';
    public const string REQUEST_ATTRIBUTE = '_liveux_pb_preview';

    /** @var WeakMap<Request, array<string, bool>> */
    private WeakMap $resolved;

    public function __construct(
        private readonly ?RequestStack $requestStack = null,
        private readonly ?PreviewTokenService $tokens = null,
    ) {
        $this->resolved = new WeakMap();
    }

    public function isPreview(PageKey $key): bool
    {
        $current = $this->requestStack?->getCurrentRequest();
        $id = $key->toString();
        if ($current !== null && isset($this->resolved[$current][$id])) {
            return $this->resolved[$current][$id];
        }

        $main = $this->requestStack?->getMainRequest();
        $currentQuery = $current !== null ? $current->query->all() : [];
        $token = $currentQuery[self::QUERY_PARAM] ?? null;
        if (!is_string($token) || $token === '') {
            $mainQuery = $main !== null ? $main->query->all() : [];
            $token = $mainQuery[self::QUERY_PARAM] ?? null;
        }

        $valid = is_string($token) && $token !== '' && $this->tokens !== null && $this->tokens->isValid($token, $key);

        if ($valid) {
            $this->markPreviewResponse();
        }

        if ($current !== null) {
            $bucket = $this->resolved[$current] ?? [];
            $bucket[$id] = $valid;
            $this->resolved[$current] = $bucket;
        }

        return $valid;
    }

    /**
     * Marks the current (and main) request as having rendered unpublished draft content
     * so PreviewResponseListener enforces private/no-store and noindex headers.
     */
    public function markPreviewResponse(): void
    {
        $this->requestStack?->getCurrentRequest()?->attributes->set(self::REQUEST_ATTRIBUTE, true);
        $this->requestStack?->getMainRequest()?->attributes->set(self::REQUEST_ATTRIBUTE, true);
    }

    public function reset(): void
    {
        $this->resolved = new WeakMap();
    }
}
