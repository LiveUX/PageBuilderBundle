<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Preview;

use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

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

    /** @var array<string, bool> */
    private array $resolved = [];

    public function __construct(
        private readonly ?RequestStack $requestStack = null,
        private readonly ?PreviewTokenService $tokens = null,
    ) {
    }

    public function isPreview(PageKey $key): bool
    {
        $id = $key->toString();
        if (isset($this->resolved[$id])) {
            return $this->resolved[$id];
        }

        $current = $this->requestStack?->getCurrentRequest();
        $main = $this->requestStack?->getMainRequest();
        $currentQuery = $current !== null ? $current->query->all() : [];
        $token = $currentQuery[self::QUERY_PARAM] ?? null;
        if (!is_string($token) || $token === '') {
            $mainQuery = $main !== null ? $main->query->all() : [];
            $token = $mainQuery[self::QUERY_PARAM] ?? null;
        }

        $valid = is_string($token) && $token !== '' && $this->tokens !== null && $this->tokens->isValid($token, $key);

        if ($valid) {
            $current?->attributes->set(self::REQUEST_ATTRIBUTE, true);
            $main?->attributes->set(self::REQUEST_ATTRIBUTE, true);
        }

        return $this->resolved[$id] = $valid;
    }

    public function reset(): void
    {
        $this->resolved = [];
    }
}
