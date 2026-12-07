<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Renderer;

use LiveUX\PageBuilderBundle\Contract\VisibilityRuleInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

/**
 * Enforces per-block `visibility.role` and `visibility.utm` targeting on the storefront
 * (fail-closed when a required role or UTM query parameter is missing).
 */
final class AudienceVisibilityRule implements VisibilityRuleInterface
{
    public const string PRIVATE_RESPONSE_ATTR = '_liveux_pb_targeted';

    public function __construct(
        private readonly ?AuthorizationCheckerInterface $authChecker = null,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function isVisible(BlockContext $context): bool
    {
        if ($context->isEditor) {
            return true;
        }

        $rawRole = is_string($context->block->visibility['role'] ?? null) ? trim($context->block->visibility['role']) : '';
        $role = strtolower($rawRole) === 'all' ? '' : $rawRole;
        $utm = is_string($context->block->visibility['utm'] ?? null) ? trim($context->block->visibility['utm']) : '';

        if ($role === '' && $utm === '') {
            return true;
        }

        $this->requestStack?->getCurrentRequest()?->attributes->set(self::PRIVATE_RESPONSE_ATTR, true);
        $this->requestStack?->getMainRequest()?->attributes->set(self::PRIVATE_RESPONSE_ATTR, true);

        if ($role !== '' && !$this->matchesRole($role)) {
            return false;
        }

        if ($utm !== '' && !$this->matchesUtm($utm)) {
            return false;
        }

        return true;
    }

    private function matchesRole(string $role): bool
    {
        if ($this->authChecker === null) {
            return false;
        }

        $lower = strtolower($role);
        try {
            if ($lower === 'guest' || $lower === 'anonymous') {
                return !$this->authChecker->isGranted('IS_AUTHENTICATED_REMEMBERED');
            }
            if ($lower === 'authenticated') {
                return $this->authChecker->isGranted('IS_AUTHENTICATED_REMEMBERED');
            }
            if (preg_match('/^ROLE_[A-Z0-9_]{1,64}$/', $role) !== 1) {
                return false;
            }

            return $this->authChecker->isGranted($role);
        } catch (AuthenticationCredentialsNotFoundException) {
            return $lower === 'guest' || $lower === 'anonymous';
        }
    }

    private function matchesUtm(string $utm): bool
    {
        $request = $this->requestStack?->getCurrentRequest() ?? $this->requestStack?->getMainRequest();
        if ($request === null) {
            return false;
        }

        $query = $request->query->all();
        if (str_contains($utm, '=')) {
            [$param, $expected] = explode('=', $utm, 2);
            $param = trim($param);
            $expected = trim($expected);
            if ($param === '' || preg_match('/^[a-zA-Z0-9_.-]{1,48}$/', $param) !== 1) {
                return false;
            }
            $actual = $query[$param] ?? null;

            return is_scalar($actual) && strcasecmp(trim((string) $actual), $expected) === 0;
        }

        $actual = $query['utm_campaign'] ?? null;

        return is_scalar($actual) && strcasecmp(trim((string) $actual), $utm) === 0;
    }
}
