<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Support;

/** IDIR display names look like "Surname, Given AEST:EX" (or "XT:Surname, Given AEST:IN" for contractors). */
final class DisplayName
{
    /** "XT:Doe, Jane AEST:EX" → "Jane Doe". Falls back to the raw value when the format is unexpected. */
    public static function clean(string $displayName): string
    {
        $split = explode(',', $displayName);
        if (count($split) !== 2) {
            return $displayName;
        }
        $colon = strpos($split[1], ':');
        if ($colon === false) {
            return $displayName;
        }
        $first = trim(substr($split[1], 0, $colon));
        $space = strrpos($first, ' ');
        if ($space === false) {
            return $displayName;
        }
        $first = trim(substr($first, 0, $space));
        $lastColon = strpos($split[0], ':');
        $last = trim($lastColon === false ? $split[0] : substr($split[0], $lastColon + 1));

        return "{$first} {$last}";
    }

    public static function surname(string $displayName): string
    {
        $parts = explode(',', $displayName);
        if (count($parts) < 2) {
            return mb_substr($displayName, 0, 40);
        }
        $surnameParts = explode(':', trim($parts[0]));

        return mb_substr(trim(count($surnameParts) > 1 ? $surnameParts[1] : $surnameParts[0]), 0, 40);
    }

    public static function givenName(string $displayName): string
    {
        $parts = explode(',', $displayName);
        if (count($parts) < 2) {
            return mb_substr($displayName, 0, 40);
        }

        return mb_substr(trim(explode(' ', trim($parts[1]))[0]), 0, 40);
    }

    /** Deterministic placeholder GUID for the development bypass (no Azure AD lookup available). */
    public static function fakeGuid(string $username): string
    {
        $hex = strtolower(substr(bin2hex(strtoupper($username)) . str_repeat('0', 32), 0, 32));

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
