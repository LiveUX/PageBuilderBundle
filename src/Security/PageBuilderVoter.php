<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * @extends Voter<string, mixed>
 */
final class PageBuilderVoter extends Voter
{
    /** @var array<string, true> */
    private const array SUPPORTED_ATTRIBUTES = [
        PageBuilderPermissions::VIEW => true,
        PageBuilderPermissions::EDIT_DRAFT => true,
        PageBuilderPermissions::PUBLISH => true,
        PageBuilderPermissions::ROLLBACK => true,
        PageBuilderPermissions::IMPORT_EXPORT => true,
        PageBuilderPermissions::RAW_HTML => true,
        PageBuilderPermissions::HIERARCHY_EDIT => true,
    ];

    public function __construct(
        private readonly string $editorRole = 'ROLE_ADMIN',
        private readonly string $rawHtmlRole = 'ROLE_SUPER_ADMIN',
        private readonly bool $allowRawHtml = false,
        private readonly ?RoleHierarchyInterface $roleHierarchy = null,
    ) {
    }

    public function supportsAttribute(string $attribute): bool
    {
        return isset(self::SUPPORTED_ATTRIBUTES[$attribute]);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return isset(self::SUPPORTED_ATTRIBUTES[$attribute]);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $directRoles = $token->getRoleNames();
        if ($directRoles === []) {
            return false;
        }

        $roles = $this->roleHierarchy !== null
            ? $this->roleHierarchy->getReachableRoleNames($directRoles)
            : $directRoles;

        if ($attribute === PageBuilderPermissions::RAW_HTML) {
            if (!$this->allowRawHtml) {
                return false;
            }

            return in_array($this->rawHtmlRole, $roles, true);
        }

        return in_array($this->editorRole, $roles, true) || in_array($this->rawHtmlRole, $roles, true);
    }
}
