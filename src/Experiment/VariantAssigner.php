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
    public const string TOUCHED_RESPONSE_ATTR = '_liveux_pb_ab_touched';

    /** @var array<string, string> */
    private array $assigned = [];

    /** @var array<string, true> */
    private array $cookieTouchedSlugs = [];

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
            if (isset($this->cookieTouchedSlugs[$slug])) {
                $this->markTouchedResponse();
            }

            return $this->assigned[$slug];
        }

        $cookieName = self::COOKIE_PREFIX . $slug;
        $request = $this->requestStack?->getCurrentRequest() ?? $this->requestStack?->getMainRequest();
        $cookies = $request !== null ? $request->cookies->all() : [];
        $existing = $cookies[$cookieName] ?? null;
        if ($existing === 'a' || $existing === 'b') {
            $this->touchedCookie = true;
            $this->cookieTouchedSlugs[$slug] = true;
            $this->markTouchedResponse();

            return $this->assigned[$slug] = $existing;
        }

        $clamped = max(0, min(100, $splitPercent));
        $variant = $clamped <= 0 ? 'a' : ($clamped >= 100 ? 'b' : (random_int(1, 100) <= $clamped ? 'b' : 'a'));
        $this->assigned[$slug] = $variant;
        if ($request !== null) {
            if (count($this->pendingCookies) < 20) {
                $this->pendingCookies[$cookieName] = $variant;
            }
            $this->touchedCookie = true;
            $this->cookieTouchedSlugs[$slug] = true;
            $this->markTouchedResponse();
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
        $this->cookieTouchedSlugs = [];
        $this->pendingCookies = [];
        $this->touchedCookie = false;
    }

    private function markTouchedResponse(): void
    {
        $current = $this->requestStack?->getCurrentRequest();
        if ($current !== null) {
            $current->attributes->set(self::TOUCHED_RESPONSE_ATTR, true);
        }
        $main = $this->requestStack?->getMainRequest();
        if ($main !== null && $main !== $current) {
            $main->attributes->set(self::TOUCHED_RESPONSE_ATTR, true);
        }
    }

    public static function sanitizeKey(string $raw): string
    {
        $clean = trim((string) preg_replace('/[^a-z0-9_-]+/', '_', strtolower(trim($raw))), '_-');
        $clean = substr($clean, 0, 48);

        return $clean !== '' ? $clean : 'default';
    }
}
