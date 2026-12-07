<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Experiment;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Assigns each visitor a sticky Variant A or Variant B for an A/B experiment via cookie.
 * Works cleanly without sessions and never leaks state across Symfony Messenger/worker requests.
 */
final class VariantAssigner implements ResetInterface
{
    public const string COOKIE_PREFIX = 'pb_ab_';

    /** @var array<string, string> */
    private array $assigned = [];

    /** @var array<string, string> */
    private array $pendingCookies = [];

    private bool $touchedCookie = false;

    public function __construct(
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    /**
     * Returns 'a' or 'b' for the given experiment, reading or scheduling a sticky cookie.
     *
     * @param int $splitPercent Percentage of visitors (0–100) assigned to Variant B
     */
    public function assign(string $experimentKey, int $splitPercent = 50): string
    {
        $slug = self::sanitizeKey($experimentKey);
        if (isset($this->assigned[$slug])) {
            return $this->assigned[$slug];
        }

        $cookieName = self::COOKIE_PREFIX . $slug;
        $request = $this->requestStack?->getCurrentRequest() ?? $this->requestStack?->getMainRequest();
        $cookies = $request !== null ? $request->cookies->all() : [];
        $existing = $cookies[$cookieName] ?? null;
        if ($existing === 'a' || $existing === 'b') {
            $this->touchedCookie = true;

            return $this->assigned[$slug] = $existing;
        }

        $clamped = max(0, min(100, $splitPercent));
        $variant = $clamped <= 0 ? 'a' : ($clamped >= 100 ? 'b' : (random_int(1, 100) <= $clamped ? 'b' : 'a'));
        $this->assigned[$slug] = $variant;
        if ($request !== null && count($this->pendingCookies) < 20) {
            $this->pendingCookies[$cookieName] = $variant;
            $this->touchedCookie = true;
        }

        return $variant;
    }

    public function hasTouchedCookie(): bool
    {
        return $this->touchedCookie;
    }

    /**
     * @return array<string, string>
     */
    public function consumePendingCookies(): array
    {
        $cookies = $this->pendingCookies;
        $this->pendingCookies = [];

        return $cookies;
    }

    public function reset(): void
    {
        $this->assigned = [];
        $this->pendingCookies = [];
        $this->touchedCookie = false;
    }

    public static function sanitizeKey(string $raw): string
    {
        $clean = trim((string) preg_replace('/[^a-z0-9_-]+/', '_', strtolower(trim($raw))), '_-');
        $clean = substr($clean, 0, 48);

        return $clean !== '' ? $clean : 'default';
    }
}
