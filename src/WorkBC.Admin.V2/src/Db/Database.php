<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Db;

use PDO;
use PDOStatement;
use WorkBC\AdminV2\Config\AppConfig;

/**
 * Thin PDO wrapper.
 *
 * Statements use named parameters (:Name). Emulated prepares are on so the same name can appear
 * several times in one statement – the report queries ported from Dapper rely on that
 * (e.g. "CAST(:RegionId AS INT4) IS NULL OR x = :RegionId"). Values are still escaped by the driver.
 */
final class Database
{
    private ?PDO $pdo = null;

    public function __construct(private readonly AppConfig $config)
    {
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new PDO($this->config->dbDsn, $this->config->dbUser, $this->config->dbPassword, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => true,
            ]);
        }

        return $this->pdo;
    }

    /**
     * @param array<string,mixed> $params
     * @return list<array<string,mixed>>
     */
    public function select(string $sql, array $params = [], int $timeoutSeconds = 0): array
    {
        if ($timeoutSeconds > 0) {
            $this->pdo()->exec('SET statement_timeout = ' . ($timeoutSeconds * 1000));
        }
        try {
            return $this->run($sql, $params)->fetchAll();
        } finally {
            if ($timeoutSeconds > 0) {
                $this->pdo()->exec('SET statement_timeout = 0');
            }
        }
    }

    /**
     * Runs a query and hands the rows to $onRow one at a time, for exports too large to hold as an array.
     *
     * @param array<string,mixed> $params
     * @param callable(array<string,mixed>):void $onRow
     */
    public function each(string $sql, array $params, callable $onRow): int
    {
        $statement = $this->run($sql, $params);
        $count = 0;
        while (($row = $statement->fetch()) !== false) {
            $onRow($row);
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed>|null
     */
    public function first(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /** @param array<string,mixed> $params */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->pdo();
        if ($pdo->inTransaction()) {
            return $work();
        }
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Current Pacific wall-clock time in the format the timestamp columns expect (= .NET DateTime.Now). */
    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /**
     * Current UTC time, for values the job board API compares with its own clock: DateTime.Now in the
     * deployed web container is UTC, not Pacific (its /etc/localtime resolves to Etc/UTC).
     */
    public static function utcNow(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** @param array<string,mixed> $params */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        foreach ($params as $name => $value) {
            $key = ':' . ltrim((string) $name, ':');
            match (true) {
                $value === null => $statement->bindValue($key, null, PDO::PARAM_NULL),
                is_int($value) => $statement->bindValue($key, $value, PDO::PARAM_INT),
                is_bool($value) => $statement->bindValue($key, $value ? 'true' : 'false', PDO::PARAM_STR),
                default => $statement->bindValue($key, (string) $value, PDO::PARAM_STR),
            };
        }
        $statement->execute();

        return $statement;
    }
}
