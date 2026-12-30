<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Controller;

use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Optional built-in Studio routes so fresh Symfony apps can start designing pages in 60 seconds
 * without writing a custom controller or admin layout.
 */
final class StudioController extends AbstractController
{
    public const string CSRF_OPEN_PAGE = 'liveux_pb_studio_open';

    public function __construct(
        private readonly PageStorageInterface $storage,
        private readonly HierarchyProviderRegistry $hierarchyRegistry,
        private readonly ?AuthorizationCheckerInterface $authChecker = null,
        private readonly ?CsrfTokenManagerInterface $csrfTokenManager = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->guardPermission(PageBuilderPermissions::VIEW);

        if ($request->isMethod('POST')) {
            $this->guardPermission(PageBuilderPermissions::EDIT_DRAFT);
            $post = $request->request->all();
            $token = is_scalar($post['_token'] ?? null) ? (string) $post['_token'] : '';
            if ($this->csrfTokenManager !== null && !$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_OPEN_PAGE, $token))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }
            if ($this->csrfTokenManager === null && !$this->isSameOriginPost($request)) {
                throw $this->createAccessDeniedException('Cross-origin POST rejected.');
            }

            $rawCode = is_scalar($post['code'] ?? null) ? trim((string) $post['code']) : '';
            if (str_starts_with(strtolower($rawCode), '__pb_')) {
                throw $this->createNotFoundException('Reserved internal PageBuilder key.');
            }
            $code = PageKey::sanitizeSegment($rawCode, '', 64);
            $locale = PageKey::sanitizeSegment(is_scalar($post['locale'] ?? null) ? (string) $post['locale'] : 'default', 'default', 24);
            $theme = PageKey::sanitizeSegment(is_scalar($post['theme'] ?? null) ? (string) $post['theme'] : 'default', 'default', 48);
            $channel = PageKey::sanitizeSegment(is_scalar($post['channel'] ?? null) ? (string) $post['channel'] : 'default', 'default', 48);

            if ($code !== '') {
                return $this->noIndexResponse($this->redirectToRoute('liveux_page_builder_studio_edit', [
                    'code' => $code,
                    'locale' => $locale,
                    'theme' => $theme,
                    'channel' => $channel,
                ]));
            }
        }

        return $this->noIndexResponse($this->render('@LiveUXPageBuilder/studio/index.html.twig', [
            'pages' => array_values(array_filter($this->storage->listPages(), static fn (PageKey $k): bool => !$k->isInternal())),
            'hierarchy_providers' => $this->hierarchyRegistry->allMetadata(),
            'csrf_token_open' => $this->csrfTokenManager?->getToken(self::CSRF_OPEN_PAGE)->getValue() ?? '',
        ]));
    }

    public function edit(string $code, Request $request): Response
    {
        $this->guardAnyPermission([PageBuilderPermissions::VIEW, PageBuilderPermissions::EDIT_DRAFT]);

        if (str_starts_with(strtolower(trim($code)), '__pb_')) {
            throw $this->createNotFoundException('Reserved internal PageBuilder key.');
        }

        $query = $request->query->all();
        $safeCode = PageKey::sanitizeSegment($code, 'home', 64);
        $locale = PageKey::sanitizeSegment(is_scalar($query['locale'] ?? null) ? (string) $query['locale'] : 'default', 'default', 24);
        $theme = PageKey::sanitizeSegment(is_scalar($query['theme'] ?? null) ? (string) $query['theme'] : 'default', 'default', 48);
        $channel = PageKey::sanitizeSegment(is_scalar($query['channel'] ?? null) ? (string) $query['channel'] : 'default', 'default', 48);

        return $this->noIndexResponse($this->render('@LiveUXPageBuilder/studio/edit.html.twig', [
            'page_key' => new PageKey($safeCode, $locale, $theme, $channel),
        ]));
    }

    public function hierarchy(string $provider): Response
    {
        $this->guardAnyPermission([PageBuilderPermissions::VIEW, PageBuilderPermissions::HIERARCHY_EDIT]);

        if (!$this->hierarchyRegistry->has($provider)) {
            throw $this->createNotFoundException(sprintf('Hierarchy provider "%s" not found.', $provider));
        }

        return $this->noIndexResponse($this->render('@LiveUXPageBuilder/studio/hierarchy.html.twig', [
            'provider' => $provider,
            'meta' => $this->hierarchyRegistry->getMetadata($provider),
        ]));
    }

    private function noIndexResponse(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function guardPermission(string $permission): void
    {
        if ($this->authChecker !== null && !$this->authChecker->isGranted($permission)) {
            throw $this->createAccessDeniedException(sprintf('Missing permission: %s', $permission));
        }
    }

    /**
     * @param list<string> $permissions
     */
    private function guardAnyPermission(array $permissions): void
    {
        if ($this->authChecker === null) {
            return;
        }

        foreach ($permissions as $permission) {
            if ($this->authChecker->isGranted($permission)) {
                return;
            }
        }

        throw $this->createAccessDeniedException(sprintf('Missing permission: %s', implode(' or ', $permissions)));
    }

    private function isSameOriginPost(Request $request): bool
    {
        $secFetchSite = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site', '')));
        if ($secFetchSite !== '' && !in_array($secFetchSite, ['same-origin', 'none'], true)) {
            return false;
        }

        $expectedAuthority = strtolower($request->getSchemeAndHttpHost());
        $origin = trim((string) $request->headers->get('Origin', ''));
        if ($origin !== '') {
            if (strtolower($origin) === 'null') {
                return false;
            }

            return $this->extractAuthority($origin) === $expectedAuthority;
        }

        $referer = trim((string) $request->headers->get('Referer', ''));
        if ($referer === '' || (str_starts_with($referer, '/') && !str_starts_with($referer, '//'))) {
            return true;
        }

        return $this->extractAuthority($referer) === $expectedAuthority;
    }

    private function extractAuthority(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !is_string($parts['scheme'] ?? null) || !is_string($parts['host'] ?? null)) {
            return null;
        }

        $authority = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
        if (isset($parts['port'])) {
            $authority .= ':' . $parts['port'];
        }

        return $authority;
    }
}
