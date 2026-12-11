<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

final readonly class PageKey
{
    /** Reserved document holding the reusable "Saved Sections" library. */
    public const string SECTIONS_CODE = '__pb_sections';

    public string $code;
    public string $locale;
    public string $theme;
    public string $channel;

    public function __construct(
        string $code,
        string $locale = 'default',
        string $theme = 'default',
        string $channel = 'default',
    ) {
        $rawCode = trim($code);
        $this->code = preg_match('/^__pb_[a-z0-9_]{1,40}$/', $rawCode) === 1
            ? $rawCode
            : self::sanitizeSegment($rawCode, 'home', 64);
        $this->locale = self::sanitizeSegment($locale, 'default', 24);
        $this->theme = self::sanitizeSegment($theme, 'default', 48);
        $this->channel = self::sanitizeSegment($channel, 'default', 48);
    }

    public static function sections(): self
    {
        return new self(self::SECTIONS_CODE);
    }

    /**
     * Internal bundle documents (e.g. Saved Sections) are hidden from page lists and audits.
     * Users cannot create them: sanitizeSegment() strips leading underscores.
     */
    public function isInternal(): bool
    {
        return str_starts_with($this->code, '__pb_');
    }

    public function toString(): string
    {
        return sprintf('%s::%s::%s::%s', $this->code, $this->locale, $this->theme, $this->channel);
    }

    public static function fromString(string $serialized): self
    {
        $parts = explode('::', $serialized);
        $rawCode = trim($parts[0] ?? '');
        $code = preg_match('/^__pb_[a-z0-9_]{1,40}$/', $rawCode) === 1 ? $rawCode : self::sanitizeSegment($rawCode, 'home', 64);

        return new self(
            code: $code,
            locale: self::sanitizeSegment($parts[1] ?? '', 'default', 24),
            theme: self::sanitizeSegment($parts[2] ?? '', 'default', 48),
            channel: self::sanitizeSegment($parts[3] ?? '', 'default', 48),
        );
    }

    public static function sanitizeSegment(string $raw, string $fallback, int $maxLength = 64): string
    {
        $clean = strtolower(trim($raw));
        $clean = preg_replace('/[^a-z0-9_-]+/', '_', $clean) ?? '';
        $clean = trim($clean, '_-');
        $clean = substr($clean, 0, max(1, min(64, $maxLength)));

        return $clean !== '' ? $clean : $fallback;
    }
}
