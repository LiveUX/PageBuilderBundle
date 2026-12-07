<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Service;

use InvalidArgumentException;
use LiveUX\PageBuilderBundle\Model\PageKey;

/**
 * Generates and verifies time-limited HMAC preview tokens for sharing unpublished drafts safely.
 */
final class PreviewTokenService
{
    public function __construct(
        private readonly string $secret,
    ) {
    }

    public function generateToken(PageKey $pageKey, int $ttlSeconds = 3600): string
    {
        if (trim($this->secret) === '') {
            throw new InvalidArgumentException('PreviewTokenService requires a non-empty secret.');
        }

        $expiresAt = time() + max(60, $ttlSeconds);
        $payload = $this->base64UrlEncode($pageKey->toString() . '|' . $expiresAt);
        $sig = hash_hmac('sha256', $payload, $this->secret);

        return $payload . '.' . $sig;
    }

    public function isValid(string $token, PageKey $expectedPageKey): bool
    {
        if (trim($this->secret) === '' || $token === '' || strlen($token) > 512) {
            return false;
        }

        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return false;
        }

        [$payload, $sig] = $parts;
        if ($payload === '' || $sig === '') {
            return false;
        }

        $expectedSig = hash_hmac('sha256', $payload, $this->secret);
        if (!hash_equals($expectedSig, $sig)) {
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
        if (!ctype_digit($expiresRaw)) {
            return false;
        }

        if ($pageKeyStr !== $expectedPageKey->toString()) {
            return false;
        }

        return (int) $expiresRaw >= time();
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
