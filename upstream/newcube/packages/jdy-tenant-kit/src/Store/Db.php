<?php

namespace Jdy2\TenantKit\Store;

use PDO;

/**
 * 很薄的 PDO 包装：kit 不依赖 Laravel，installer 把 DB::connection()->getPdo() 传进来即可。
 * SQL 只用 MySQL 与 SQLite 都认的写法（单测跑 SQLite，回环测试跑真 MySQL）。
 */
final class Db
{
    public function __construct(public readonly PDO $pdo, public readonly string $database = '')
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** @return list<array<string, mixed>> */
    public function select(string $sql, array $bind = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute(array_values($bind));

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function first(string $sql, array $bind = []): ?array
    {
        $rows = $this->select($sql, $bind);

        return $rows[0] ?? null;
    }

    public function exec(string $sql, array $bind = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute(array_values($bind));

        return $st->rowCount();
    }

    /** @param array<string, mixed> $row */
    public function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = 'INSERT INTO '.$this->q($table).' ('.implode(',', array_map([$this, 'q'], $cols)).') VALUES ('.implode(',', array_fill(0, count($cols), '?')).')';
        $this->exec($sql, array_values($row));

        return (int) $this->pdo->lastInsertId();
    }

    public function hasTable(string $table): bool
    {
        if ($this->driver() === 'sqlite') {
            return $this->first("SELECT name FROM sqlite_master WHERE type='table' AND name=?", [$table]) !== null;
        }

        return $this->first('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) !== null;
    }

    /** @param list<int> $ids */
    public static function in(array $ids): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return $ids === [] ? '(NULL)' : '('.implode(',', $ids).')';
    }

    public function q(string $name): string
    {
        return $this->driver() === 'sqlite' ? '"'.str_replace('"', '""', $name).'"' : '`'.str_replace('`', '``', $name).'`';
    }
}
