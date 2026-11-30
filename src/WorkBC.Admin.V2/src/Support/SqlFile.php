<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Support;

/**
 * Loads a report query from resources/sql.
 *
 * The files hold the statements exactly as they appear in the .NET admin's Dapper query services,
 * including the "@Name" parameter markers, so the two can be diffed. They are rewritten to PDO's
 * ":Name" form here.
 */
final class SqlFile
{
    /** @var array<string,string> */
    private static array $cache = [];

    /** @param array<string,string> $placeholders literal "{name}" replacements – never pass user input */
    public static function load(string $name, array $placeholders = []): string
    {
        if (!isset(self::$cache[$name])) {
            $path = dirname(__DIR__, 2) . "/resources/sql/{$name}.sql";
            $sql = @file_get_contents($path);
            if ($sql === false) {
                throw new \RuntimeException("SQL resource not found: {$name}");
            }
            self::$cache[$name] = self::toPdoParams($sql);
        }
        $sql = self::$cache[$name];
        foreach ($placeholders as $key => $value) {
            $sql = str_replace('{' . $key . '}', $value, $sql);
        }

        return $sql;
    }

    public static function toPdoParams(string $sql): string
    {
        return preg_replace('/(?<![@\w])@([A-Za-z_]\w*)/', ':$1', $sql) ?? $sql;
    }
}
