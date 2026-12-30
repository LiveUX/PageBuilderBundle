<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Service;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translates PageBuilder UI strings (LiveUXPageBuilderBundle domain) with a safe English fallback,
 * including block and block-group names so the Studio library follows the editor's language.
 */
final class UiTranslator
{
    public const string DOMAIN = 'LiveUXPageBuilderBundle';

    public function __construct(
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function trans(string $key, string $default, array $parameters = []): string
    {
        $cleanParams = $this->placeholders($parameters);
        if ($this->translator === null) {
            return $default !== '' ? strtr($default, $cleanParams) : $key;
        }

        $translated = $this->translator->trans($key, $cleanParams, self::DOMAIN);

        return $translated !== $key ? $translated : strtr($default, $cleanParams);
    }

    /**
     * Block labels: page_builder.blocks.core_hero_slider (dots in the type become underscores).
     */
    public function blockLabel(string $type, string $default): string
    {
        return $this->trans('page_builder.blocks.' . self::slug($type), $default);
    }

    /**
     * Block descriptions: page_builder.block_descriptions.core_hero_slider.
     */
    public function blockDescription(string $type, string $default): string
    {
        return $this->trans('page_builder.block_descriptions.' . self::slug($type), $default);
    }

    /**
     * Group labels: page_builder.groups.hero_banners for "Hero & Banners".
     */
    public function groupLabel(string $group): string
    {
        return $this->trans('page_builder.groups.' . self::slug($group), $group);
    }

    public static function slug(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($value)), '_');
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, string>
     */
    private function placeholders(array $parameters): array
    {
        $out = [];
        foreach ($parameters as $name => $value) {
            $out[(string) $name] = is_scalar($value) ? (string) $value : '';
        }

        return $out;
    }
}
