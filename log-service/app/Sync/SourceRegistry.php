<?php

namespace App\Sync;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * 读 ops/sync-sources.json，按只读账号「看得见」的表和列展开成具体的 SourceDef 列表。
 *
 * 看得见 = information_schema 里有（MySQL 只列出账号有权限的表 / 列），所以授权范围就是汇聚范围：
 * 没授权的表不读、没授权的列不选（源表结构变了也不会因为选了不存在的列而整表失败）。
 * 测试用 sqlite（ATTACH 的库当作 MySQL 的库）。
 */
final class SourceRegistry
{
    private const NAME_RE = '/^[a-z0-9_]{1,64}$/';

    /** @var array<string, mixed>|null */
    private static ?array $specCache = null;

    /** @return array<string, mixed> */
    public static function spec(): array
    {
        $path = (string) config('logsync.spec');
        if (self::$specCache !== null && (self::$specCache['_path'] ?? null) === $path) {
            return self::$specCache;
        }
        $raw = is_file($path) ? file_get_contents($path) : false;
        $spec = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($spec) || ! is_array($spec['sources'] ?? null)) {
            throw new RuntimeException('sync spec missing or invalid');
        }
        $spec['_path'] = $path;

        return self::$specCache = $spec;
    }

    public static function forget(): void
    {
        self::$specCache = null;
    }

    /** 汇聚器写入用的全部 source 名（写入口对共享口令保留这些名字） @return list<string> */
    public static function sourceNames(): array
    {
        try {
            return array_values(array_unique(array_map(static fn ($s) => (string) ($s['source'] ?? ''), self::spec()['sources'])));
        } catch (RuntimeException) {
            return [];
        }
    }

    /**
     * @param  list<string>|null  $only  只要这些 key（JSON 里的 key）
     * @return array{0: list<SourceDef>, 1: list<array{key: string, reason: string}>}  [可汇聚的表, 跳过的及原因]
     */
    public static function resolve(ConnectionInterface $reader, ?array $only = null): array
    {
        $prefix = (string) config('logsync.db_prefix', 'jdy2_');
        $deny = (string) config('logsync.deny_db_re', '/^$/');
        $visible = self::visible($reader, $prefix);
        $defs = [];
        $skipped = [];
        foreach (self::spec()['sources'] as $s) {
            $key = (string) ($s['key'] ?? '');
            if ($key === '' || ($only !== null && ! in_array($key, $only, true))) {
                continue;
            }
            if (! self::validSpec($s)) {
                $skipped[] = ['key' => $key, 'reason' => 'spec_invalid'];

                continue;
            }
            $targets = [];   // [db, table, ctx]
            if (isset($s['db'])) {
                $targets[] = [$prefix.$s['db'], (string) $s['table'], []];
            } else {
                foreach ($visible as $db => $tables) {
                    if (! str_starts_with($db, $prefix) || ! preg_match('/^'.$s['db_re'].'$/', substr($db, strlen($prefix)), $dm)) {
                        continue;
                    }
                    foreach (array_keys($tables) as $t) {
                        if (preg_match('/^'.$s['table_re'].'$/', $t, $tm)) {
                            $targets[] = [$db, $t, ['company_id' => $dm[1] ?? '', 'system_id' => $tm[1] ?? '']];
                        }
                    }
                }
            }
            foreach ($targets as [$db, $table, $ctx]) {
                $label = $ctx === [] ? $key : $key.':'.$db.'.'.$table;
                if (preg_match($deny, $db)) {
                    $skipped[] = ['key' => $label, 'reason' => 'db_denied'];

                    continue;
                }
                $cols = $visible[$db][$table] ?? null;
                if ($cols === null) {
                    $skipped[] = ['key' => $label, 'reason' => 'not_visible'];

                    continue;
                }
                $want = array_values(array_intersect((array) $s['columns'], $cols));
                $time = isset($s['time']) ? (string) $s['time'] : null;
                if (! in_array($s['id'], $want, true) || ($time !== null && ! in_array($time, $want, true))) {
                    $skipped[] = ['key' => $label, 'reason' => 'key_columns_not_visible'];

                    continue;
                }
                $defs[] = new SourceDef(
                    cursorKey: $ctx === [] ? $key : $key.':'.$db.'.'.$table,
                    source: (string) $s['source'],
                    kind: (string) $s['kind'],
                    db: $db,
                    table: $table,
                    idCol: (string) $s['id'],
                    timeCol: $time,
                    tz: (string) ($s['tz'] ?? 'UTC'),
                    settle: (string) ($s['settle'] ?? 'time'),
                    mapper: (string) $s['mapper'],
                    columns: $want,
                    spec: $s,
                    ctx: $ctx,
                );
            }
        }

        return [$defs, $skipped];
    }

    /** @param array<string, mixed> $s */
    private static function validSpec(array $s): bool
    {
        if (! in_array($s['kind'] ?? null, ['audit', 'event'], true) || ! is_string($s['mapper'] ?? null) || ! method_exists(Mappers::class, $s['mapper'])) {
            return false;
        }
        if (! is_string($s['source'] ?? null) || ! preg_match('/^sync\.[a-z0-9_-]{1,40}$/', $s['source'])) {
            return false;
        }
        if (! is_array($s['columns'] ?? null) || ! is_string($s['id'] ?? null)) {
            return false;
        }
        foreach ($s['columns'] as $c) {
            if (! is_string($c) || ! preg_match(self::NAME_RE, $c)) {
                return false;
            }
        }
        if (isset($s['db'])) {
            return is_string($s['db']) && preg_match(self::NAME_RE, $s['db']) && is_string($s['table'] ?? null) && preg_match(self::NAME_RE, $s['table']);
        }
        // 动态来源：只允许字母数字下划线和 ([0-9]+) 分组，不接受任意正则
        $re = '/^[a-z0-9_]*(\(\[0-9\]\+\)[a-z0-9_]*)?$/';

        return is_string($s['db_re'] ?? null) && is_string($s['table_re'] ?? null) && preg_match($re, $s['db_re']) && preg_match($re, $s['table_re']);
    }

    /**
     * 只读账号看得见的 库 → 表 → 列。
     *
     * @return array<string, array<string, list<string>>>
     */
    public static function visible(ConnectionInterface $reader, string $prefix): array
    {
        $out = [];
        if ($reader->getDriverName() === 'sqlite') {
            foreach ($reader->select('PRAGMA database_list') as $d) {
                $db = (string) $d->name;
                if (! str_starts_with($db, $prefix)) {
                    continue;
                }
                foreach ($reader->select("SELECT name FROM \"{$db}\".sqlite_master WHERE type = 'table'") as $t) {
                    foreach ($reader->select("PRAGMA \"{$db}\".table_info(\"{$t->name}\")") as $c) {
                        $out[$db][(string) $t->name][] = (string) $c->name;
                    }
                }
            }

            return $out;
        }
        $rows = $reader->select(
            'SELECT TABLE_SCHEMA AS s, TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA LIKE ? ORDER BY TABLE_SCHEMA, TABLE_NAME, ORDINAL_POSITION',
            [str_replace('_', '\\_', $prefix).'%']
        );
        foreach ($rows as $r) {
            $out[(string) $r->s][(string) $r->t][] = (string) $r->c;
        }

        return $out;
    }
}
