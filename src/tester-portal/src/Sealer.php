<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/**
 * Encrypted, tamper-proof, expiring tokens (libsodium secretbox). The portal keeps no server-side
 * state: the session cookie, the pending sign-in cookie and the IP probe tokens are all sealed
 * values, so any replica can read what another one issued.
 *
 * Each purpose gets its own key, so a token sealed for one use is rejected for every other.
 */
final class Sealer
{
    public function __construct(private readonly string $secret)
    {
    }

    /** @param array<string,mixed> $data */
    public function seal(string $purpose, array $data, int $ttlSeconds): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = json_encode(['exp' => time() + $ttlSeconds, 'data' => $data], JSON_THROW_ON_ERROR);

        return sodium_bin2base64($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key($purpose)), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /** @return array<string,mixed>|null null when forged, expired, or sealed for another purpose */
    public function open(string $purpose, string $token): ?array
    {
        try {
            $raw = sodium_base642bin($token, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
        if (strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key($purpose),
        );
        $payload = $plain === false ? null : json_decode($plain, true);
        if (!is_array($payload) || !is_array($payload['data'] ?? null) || (int) ($payload['exp'] ?? 0) < time()) {
            return null;
        }

        return $payload['data'];
    }

    private function key(string $purpose): string
    {
        return sodium_crypto_generichash($purpose, sodium_crypto_generichash($this->secret), SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
