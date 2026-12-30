<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Service;

use InvalidArgumentException;
use LiveUX\PageBuilderBundle\Model\PageKey;
use Psr\Clock\ClockInterface;

/**
 * Generates and verifies time-limited HMAC preview tokens for sharing unpublished drafts safely.
 */
final class PreviewTokenService
{
    private const string HMAC_DOMAIN = 'liveux_pb_preview:v1:';
    private const int MAX_TTL_SECONDS = 31_536_000;

    public function __construct(
        private readonly string $secret,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    public function generateToken(PageKey $pageKey, int $ttlSeconds = 3600): string
    {
        if (trim($this->secret) === '') {
            throw new InvalidArgumentException('PreviewTokenService requires a non-empty secret.');
        }
        if ($pageKey->isInternal()) {
            throw new InvalidArgumentException('Preview tokens cannot be generated for internal documents.');
        }

        $boundedTtl = min(self::MAX_TTL_SECONDS, max(60, $ttlSeconds));
        $expiresAt = $this->now() + $boundedTtl;
        $payload = $this->base64UrlEncode($pageKey->toString() . '|' . $expiresAt);
        $sig = hash_hmac('sha256', self::HMAC_DOMAIN . $payload, $this->secret);

        return $payload . '.' . $sig;
    }

    public function isValid(string $token, PageKey $expectedPageKey): bool
    {
        if ($expectedPageKey->isInternal() || trim($this->secret) === '' || $token === '' || strlen($token) > 512) {
            return false;
        }

        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return false;
        }

        [$payload, $sig] = $parts;
        if ($payload === '' || strlen($sig) !== 64 || !ctype_xdigit($sig)) {
            return false;
        }

        $expectedSig = hash_hmac('sha256', self::HMAC_DOMAIN . $payload, $this->secret);
        $legacySig = hash_hmac('sha256', $payload, $this->secret);
        if (!hash_equals($expectedSig, $sig) && !hash_equals($legacySig, $sig)) {
            return false;
        }

        $decoded = $this->base64UrlDecode($payload);
        if ($decoded === null) {
            return false;
        }

        $sepPos = strrpos($decoded, '|');
        if ($sepPos === false) {
            return false;
        }

        $pageKeyStr = substr($decoded, 0, $sepPos);
        $expiresRaw = substr($decoded, $sepPos + 1);
        if ($expiresRaw === '' || strlen($expiresRaw) > 12 || !ctype_digit($expiresRaw)) {
            return false;
        }

        if ($pageKeyStr !== $expectedPageKey->toString()) {
            return false;
        }

        return (int) $expiresRaw >= $this->now();
    }

    private function now(): int
    {
        return $this->clock !== null ? $this->clock->now()->getTimestamp() : time();
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): ?string
    {
        $padded = strtr($value, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem !== 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }

        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }
}
