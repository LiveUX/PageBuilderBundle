<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Bridge\MenuBuilder;

use InvalidArgumentException;
use LiveUX\MenuBuilderBundle\Contract\MenuStorageInterface;
use LiveUX\MenuBuilderBundle\Model\MenuDefinition;
use LiveUX\MenuBuilderBundle\Service\MenuManager;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

/**
 * Optional Studio helper bridge registered only when liveux/menu-builder-bundle is installed.
 * Enables one-click menu creation and embedded MenuBuilder modal editing from inside PageBuilder Studio.
 */
final class MenuBuilderStudioBridge
{
    /** @var list<string> */
    private readonly array $allowedMenus;

    private readonly string $editorUrlPattern;

    /**
     * @param list<string> $allowedMenus
     */
    public function __construct(
        private readonly MenuManager $menuManager,
        private readonly MenuStorageInterface $menuStorage,
        array $allowedMenus = [],
        string $editorUrlPattern = '',
        private readonly LinkValidator $linkValidator = new LinkValidator(),
    ) {
        $this->allowedMenus = array_values(array_unique(array_filter(
            array_map(static fn (mixed $code): string => is_string($code) ? trim($code) : '', $allowedMenus),
            static fn (string $code): bool => $code !== '',
        )));
        $this->editorUrlPattern = trim($editorUrlPattern);
    }

    public static function isValidMenuCode(string $code, int $maxLength = 64): bool
    {
        $trimmed = trim($code);
        if ($trimmed === '' || strlen($trimmed) > $maxLength) {
            return false;
        }
        if (preg_match('/^[a-zA-Z0-9_-]+$/', $trimmed) !== 1) {
            return false;
        }

        return preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/i', $trimmed) !== 1;
    }

    public static function normalizeMenuLocale(?string $locale): ?string
    {
        if ($locale === null) {
            return null;
        }

        $trimmed = trim($locale);
        if ($trimmed === '' || $trimmed === 'default') {
            return null;
        }

        return preg_match('/^[a-zA-Z0-9_-]{2,16}$/', $trimmed) === 1 ? $trimmed : null;
    }

    public function canCreateMenus(): bool
    {
        return $this->allowedMenus === [];
    }

    public function isAllowed(string $code): bool
    {
        $trimmed = trim($code);
        if (!self::isValidMenuCode($trimmed, 64)) {
            return false;
        }

        if ($this->allowedMenus === []) {
            return true;
        }

        return in_array($trimmed, $this->allowedMenus, true);
    }

    public function createMenu(string $name, ?string $locale = null): MenuDefinition
    {
        $cleanName = trim($name);
        if ($cleanName === '') {
            throw new InvalidArgumentException('Menu name cannot be empty.');
        }

        $displayName = mb_substr($cleanName, 0, 80);
        $baseCode = $this->slugifyCode($displayName);
        if ($this->allowedMenus !== [] && !in_array($baseCode, $this->allowedMenus, true)) {
            throw new InvalidArgumentException(sprintf('Menu code "%s" is not allowed by allowed_menus.', $baseCode));
        }

        $resolvedLocale = $this->normalizeLocale($locale);
        $code = $this->allocateUniqueCode($baseCode, $resolvedLocale);
        if (!$this->isAllowed($code)) {
            throw new InvalidArgumentException(sprintf('Menu code "%s" is not allowed by allowed_menus.', $code));
        }

        return $this->menuManager->saveRawTree(
            code: $code,
            rawItems: [],
            name: $displayName,
            maxDepth: 4,
            locale: $resolvedLocale,
        );
    }

    public function getEditorUrl(string $code): ?string
    {
        $trimmed = trim($code);
        if ($this->editorUrlPattern === '' || !$this->isAllowed($trimmed)) {
            return null;
        }

        $url = str_replace('{code}', rawurlencode($trimmed), $this->editorUrlPattern);
        $sanitized = $this->linkValidator->sanitize($url);

        return $sanitized !== '' ? $sanitized : null;
    }

    public function normalizeLocale(?string $locale): ?string
    {
        return self::normalizeMenuLocale($locale);
    }

    private function menuCodeExists(string $code, ?string $locale): bool
    {
        if ($this->menuStorage->find($code, $locale) !== null) {
            return true;
        }

        return $locale !== null && $this->menuStorage->find($code, null) !== null;
    }

    private function allocateUniqueCode(string $baseCode, ?string $locale): string
    {
        if (!$this->menuCodeExists($baseCode, $locale)) {
            return $baseCode;
        }

        for ($i = 2; $i <= 50; ++$i) {
            $suffix = '-' . $i;
            $candidate = substr($baseCode, 0, 64 - strlen($suffix)) . $suffix;
            if (!$this->menuCodeExists($candidate, $locale)) {
                return $candidate;
            }
        }

        return substr($baseCode, 0, 55) . '-' . bin2hex(random_bytes(4));
    }

    private function slugifyCode(string $value): string
    {
        $transliterated = strtr($value, [
            'Ç' => 'c', 'ç' => 'c',
            'Ğ' => 'g', 'ğ' => 'g',
            'İ' => 'i', 'I' => 'i', 'ı' => 'i',
            'Ö' => 'o', 'ö' => 'o',
            'Ş' => 's', 'ş' => 's',
            'Ü' => 'u', 'ü' => 'u',
        ]);

        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $transliterated));
        $slug = trim($slug, '-_');
        if ($slug === '' || preg_match('/^[a-z0-9]/', $slug) !== 1) {
            return 'menu-' . bin2hex(random_bytes(3));
        }
        if (preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])$/i', $slug) === 1) {
            $slug = 'menu-' . $slug;
        }

        return substr($slug, 0, 48);
    }
}
