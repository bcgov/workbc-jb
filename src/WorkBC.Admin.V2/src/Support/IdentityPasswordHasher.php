<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Support;

/**
 * ASP.NET Core Identity V3 password hashes, so accounts created here can sign in through the
 * existing job board (WorkBC.Web) and vice versa.
 *
 * Layout (base64): 0x01 | PRF uint32 BE | iterations uint32 BE | salt length uint32 BE | salt | subkey
 * with PRF 1 = HMAC-SHA256, 10,000 iterations, 16-byte salt and 32-byte subkey – the .NET 6 defaults.
 */
final class IdentityPasswordHasher
{
    private const PRF_HASHES = [0 => 'sha1', 1 => 'sha256', 2 => 'sha512'];

    public static function hash(string $password, ?string $salt = null): string
    {
        $salt ??= random_bytes(16);
        $subkey = hash_pbkdf2('sha256', $password, $salt, 10000, 32, true);

        return base64_encode("\x01" . pack('N3', 1, 10000, strlen($salt)) . $salt . $subkey);
    }

    public static function verify(string $hash, string $password): bool
    {
        $bytes = base64_decode($hash, true);
        if ($bytes === false || strlen($bytes) < 13 || $bytes[0] !== "\x01") {
            return false;
        }
        /** @var array{prf:int, iterations:int, saltLength:int} $header */
        $header = unpack('Nprf/Niterations/NsaltLength', substr($bytes, 1, 12));
        $algorithm = self::PRF_HASHES[$header['prf']] ?? null;
        if ($algorithm === null || $header['saltLength'] < 16 || $header['iterations'] < 1) {
            return false;
        }
        $salt = substr($bytes, 13, $header['saltLength']);
        $subkey = substr($bytes, 13 + $header['saltLength']);
        if (strlen($salt) !== $header['saltLength'] || strlen($subkey) < 16) {
            return false;
        }

        return hash_equals($subkey, hash_pbkdf2($algorithm, $password, $salt, $header['iterations'], strlen($subkey), true));
    }

    /**
     * Password rules of the job board (Identity defaults with RequireNonAlphanumeric and RequireLowercase off).
     * Returns the first problem in Identity's own wording, or null when the password is acceptable.
     */
    public static function validate(string $password): ?string
    {
        if (mb_strlen($password) < 6) {
            return 'Passwords must be at least 6 characters.';
        }
        if (!preg_match('/[0-9]/', $password)) {
            return "Passwords must have at least one digit ('0'-'9').";
        }
        if (!preg_match('/[A-Z]/', $password)) {
            return "Passwords must have at least one uppercase ('A'-'Z').";
        }

        return null;
    }
}
