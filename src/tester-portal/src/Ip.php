<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/** IP address helpers: finding the caller's address behind the proxies, and CIDR arithmetic. */
final class Ip
{
    /**
     * The caller's public address, taken only from a value the caller cannot forge.
     *
     * $source is one of:
     *  - "cloudfront-viewer-address": the header CloudFront sets itself ("203.0.113.9:46532"); it replaces
     *    anything the browser sent under that name. The origin request policy must forward it.
     *  - "x-forwarded-for:N": the entry N places from the right of X-Forwarded-For, N being the number of
     *    trusted proxies that appended an address after the caller's (CloudFront + ALB = 1). Entries to
     *    the left of that are whatever the caller typed, so they are never used.
     *  - "remote-addr": the TCP peer, for a pod reached with no proxy in front.
     *
     * @param array<string,string> $headers lower-cased header names
     */
    public static function fromRequest(string $source, array $headers, string $remoteAddr): ?string
    {
        if ($source === 'cloudfront-viewer-address') {
            return self::stripPort($headers['cloudfront-viewer-address'] ?? '');
        }
        if (preg_match('/^x-forwarded-for(?::(\d+))?$/', $source, $m)) {
            $entries = array_values(array_filter(array_map('trim', explode(',', $headers['x-forwarded-for'] ?? '')), 'strlen'));
            $index = count($entries) - 1 - (int) ($m[1] ?? 1);

            return $index >= 0 ? self::normalize($entries[$index]) : null;
        }
        if ($source === 'remote-addr') {
            return self::normalize($remoteAddr);
        }

        return null;
    }

    /** "198.51.100.10:46532", "[2001:db8::1]:46532" and CloudFront's unbracketed "2001:db8:0:0:0:0:0:1:46532" → address. */
    public static function stripPort(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^\[([0-9a-fA-F:.]+)\](?::\d+)?$/', $value, $m)) {
            return self::normalize($m[1]);
        }
        $colon = strrpos($value, ':');
        if ($colon === false || !preg_match('/^\d+$/', substr($value, $colon + 1))) {
            return null;
        }

        return self::normalize(substr($value, 0, $colon));
    }

    /** Canonical text form, or null when the value is not an IP address. IPv4-mapped IPv6 becomes plain IPv4. */
    public static function normalize(string $ip): ?string
    {
        $packed = @inet_pton(trim($ip));
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed) ?: null;
    }

    public static function isV6(string $ip): bool
    {
        return str_contains($ip, ':');
    }

    /** @return 'ipv4'|'ipv6' */
    public static function family(string $ip): string
    {
        return self::isV6($ip) ? 'ipv6' : 'ipv4';
    }

    /** False for private, loopback, link-local and other reserved ranges: those never reach CloudFront. */
    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * The entry stored in the WAF IP set: /32 for IPv4; /128 by default for IPv6 (or an enclosing
     * network of $ipv6PrefixLength bits when configured).
     */
    public static function toCidr(string $ip, int $ipv6PrefixLength = 128): string
    {
        if (!self::isV6($ip)) {
            return $ip . '/32';
        }

        return inet_ntop(self::mask((string) inet_pton($ip), $ipv6PrefixLength)) . '/' . $ipv6PrefixLength;
    }

    /** True when the address block $inner lies entirely inside $outer (same block included). */
    public static function cidrContains(string $outer, string $inner): bool
    {
        $a = self::parseCidr($outer);
        $b = self::parseCidr($inner);
        if ($a === null || $b === null || strlen($a[0]) !== strlen($b[0]) || $a[1] > $b[1]) {
            return false;
        }

        return self::mask($a[0], $a[1]) === self::mask($b[0], $a[1]);
    }

    /** @return array{0:string,1:int}|null packed address and prefix length */
    private static function parseCidr(string $cidr): ?array
    {
        [$address, $prefix] = array_pad(explode('/', trim($cidr), 2), 2, null);
        $packed = @inet_pton((string) $address);
        if ($packed === false) {
            return null;
        }
        $bits = strlen($packed) * 8;
        if ($prefix === null) {
            return [$packed, $bits];
        }

        return preg_match('/^\d+$/', $prefix) && (int) $prefix <= $bits ? [$packed, (int) $prefix] : null;
    }

    private static function mask(string $packed, int $prefix): string
    {
        $out = '';
        foreach (str_split($packed) as $i => $byte) {
            $keep = max(0, min(8, $prefix - $i * 8));
            $out .= chr(ord($byte) & (0xFF << (8 - $keep)) & 0xFF);
        }

        return $out;
    }
}
