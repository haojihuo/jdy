<?php

namespace App\Jdy2SystemTrash\Purge;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * 附件有没有被「这个系统以外」的地方用着。
 *
 * 单据转换、数据流、官网、AI 页面都是把附件地址抄一份过去，所以按地址里的随机编号，把所有企业库、所有企业的 Mongo、中心各服务的库整个找一遍。
 * 只跳过这个系统自己的数据和日志库。找到就算被引用；该看的库看不到，就当查不准，一个附件都不清。
 */
final class RefScan
{
    /** 按企业库前缀推出来的中心库，少一个就不清附件 */
    public const REQUIRED = ['site', 'page', 'docgen', 'market', 'installer', 'partner', 'newcube', 'newcube_ai', 'newcube_forms'];

    /** 只存附件编号、不存地址的列 */
    private const ID_COLUMNS = ['oss_file_id', 'avatar_file_id', 'logo_file_id', 'receipt_file_id', 'signature_file_id', 'origin_file_id', 'sandbox_file_id', 'attachment_file_ids', 'attachment_file_ids_json'];

    private const CONN = 'jdy2_trash_scan';

    private const UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    /** @var array<string, int> 随机编号 => 附件号 */
    private array $uuids = [];

    /** @var array<int, true> */
    private array $ids = [];

    /** @var array<int, array<string, true>> */
    private array $found = [];

    public function __construct(private readonly Docs $docs) {}

    /**
     * @param  list<array{id: int, key: string}>  $files
     * @param  array<string, true>  $records  这个系统自己的单据编号（明细没有系统号，靠它认）
     * @return array<int, string> 附件号 => 不清的原因
     */
    public function run(int $companyId, int $systemId, array $files, array $records): array
    {
        if ($files === []) {
            return [];
        }
        $this->uuids = $this->ids = $this->found = [];
        $out = [];
        foreach ($files as $f) {
            if (preg_match(self::UUID, basename($f['key']), $m) !== 1) {
                $out[$f['id']] = '地址里没有随机编号，查不了引用';

                continue;
            }
            $this->uuids[strtolower($m[0])] = $f['id'];
            $this->ids[$f['id']] = true;
        }

        [$tenants, $central, $missing] = $this->databases();
        if ($missing !== []) {
            return $out + array_fill_keys(array_keys($this->ids), '查不了引用：读不到库 '.implode('、', $missing));
        }
        if ($this->onWebsite($central, $companyId, $systemId)) {
            return $out + array_fill_keys(array_keys($this->ids), '官网引用了这个系统，已发布的页面里可能还在用');
        }

        $this->open();
        try {
            foreach ($this->plan(array_merge(array_keys($tenants), $central)) as $db => $tables) {
                foreach ($tables as $table => $columns) {
                    $this->table($db, $table, $columns, $companyId, $systemId, ($tenants[$db] ?? 0) === $companyId, isset($tenants[$db]));
                }
            }
            foreach ($tenants as $db => $cid) {
                $this->mongo($db, $cid === $companyId ? $systemId : 0, $records);
            }
        } finally {
            DB::purge(self::CONN);
        }
        foreach ($this->found as $id => $where) {
            $names = array_keys($where);
            $out[$id] = '别处还在用：'.implode('、', array_slice($names, 0, 3)).(count($names) > 3 ? ' 等 '.count($names).' 处' : '');
        }

        return $out;
    }

    /** @return array{0: array<string, int>, 1: list<string>, 2: list<string>} 企业库 => 企业号；中心库；读不到的 */
    private function databases(): array
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');
        $stem = (string) preg_replace('/company_$/', '', $prefix);
        $all = array_map(static fn (object $r): string => (string) $r->n, DB::select('select SCHEMA_NAME as n from information_schema.SCHEMATA'));
        $tenants = [];
        $central = [];
        foreach ($all as $db) {
            if (preg_match('/^'.preg_quote($prefix, '/').'([1-9]\d*)$/', $db, $m) === 1) {
                $tenants[$db] = (int) $m[1];
            } elseif ($stem !== '' && str_starts_with($db, $stem) && ! str_ends_with($db, '_log')) {
                $central[] = $db;
            }
        }
        $need = (array) config('jdy2_system_trash_purge.reference_databases', []) ?: array_map(static fn (string $s): string => $stem.$s, self::REQUIRED);

        return [$tenants, array_values(array_unique(array_merge($central, array_intersect($need, $all)))), array_values(array_diff($need, $all))];
    }

    /** @param list<string> $central */
    private function onWebsite(array $central, int $companyId, int $systemId): bool
    {
        foreach ($central as $db) {
            $has = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $db)->where('TABLE_NAME', 'site_content_bindings')->whereIn('COLUMN_NAME', ['company_id', 'system_id'])->count();
            if ($has === 2 && DB::table($db.'.site_content_bindings')->where('company_id', $companyId)->where('system_id', $systemId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $databases
     * @return array<string, array<string, array{text: list<string>, id: list<string>, company: ?string, system: ?string}>>
     */
    private function plan(array $databases): array
    {
        $out = [];
        $rows = DB::table('information_schema.COLUMNS as c')
            ->join('information_schema.TABLES as t', static fn ($j) => $j->on('t.TABLE_SCHEMA', '=', 'c.TABLE_SCHEMA')->on('t.TABLE_NAME', '=', 'c.TABLE_NAME'))
            ->where('t.TABLE_TYPE', 'BASE TABLE')->whereIn('c.TABLE_SCHEMA', $databases)
            ->get(['c.TABLE_SCHEMA as d', 'c.TABLE_NAME as t', 'c.COLUMN_NAME as c', 'c.DATA_TYPE as y', 'c.CHARACTER_MAXIMUM_LENGTH as l']);
        foreach ($rows as $r) {
            if (in_array($r->t, ['oss_files', 'oss_file_variants', 'migrations'], true)) {
                continue;
            }
            $p = &$out[$r->d][$r->t];
            $p ??= ['text' => [], 'id' => [], 'company' => null, 'system' => null];
            $name = strtolower((string) $r->c);
            if (in_array($name, self::ID_COLUMNS, true)) {
                $p['id'][] = (string) $r->c;
            } elseif (in_array($r->y, ['json', 'text', 'mediumtext', 'longtext', 'tinytext'], true) || (in_array($r->y, ['varchar', 'char'], true) && (int) $r->l >= 60)) {
                $p['text'][] = (string) $r->c;
            }
            in_array($name, ['company_id', 'enterprise_id'], true) && $p['company'] = (string) $r->c;
            in_array($name, ['system_id', 'system_app_id'], true) && $p['system'] = (string) $r->c;
            unset($p);
        }

        return $out;
    }

    /** @param array{text: list<string>, id: list<string>, company: ?string, system: ?string} $columns */
    private function table(string $db, string $table, array $columns, int $companyId, int $systemId, bool $home, bool $tenant): void
    {
        if ($columns['text'] === [] && $columns['id'] === []) {
            return;
        }
        // 这个系统自己的专用表
        if ($home && str_starts_with($table, Catalog::prefix($systemId))) {
            return;
        }
        $base = function () use ($db, $table, $columns, $companyId, $systemId, $home, $tenant) {
            $q = $this->conn()->table($db.'.'.$table);
            $s = $columns['system'];
            if ($home && $s !== null) {
                $q->where(static fn ($w) => $w->whereNull($s)->orWhere($s, '<>', $systemId));
            } elseif (! $tenant && $s !== null && $columns['company'] !== null) {
                $c = $columns['company'];
                $q->where(static fn ($w) => $w->whereNull($s)->orWhere($s, '<>', $systemId)->orWhereNull($c)->orWhere($c, '<>', $companyId));
            }

            return $q;
        };
        if ($columns['text'] !== []) {
            $q = $base()->select($columns['text'])->where(static function ($w) use ($columns, $systemId): void {
                foreach ($columns['text'] as $c) {
                    $w->orWhere($c, 'like', '%'.Files::DOMAIN.'%'.$systemId.'-%');
                }
            });
            foreach ($q->cursor() as $row) {
                foreach ((array) $row as $v) {
                    is_string($v) && $this->look($v, $db.'.'.$table);
                }
            }
        }
        foreach ($columns['id'] as $c) {
            foreach ($base()->select([$c.' as v'])->whereNotNull($c)->cursor() as $row) {
                if (preg_match_all('/\d+/', (string) $row->v, $m) > 0) {
                    foreach ($m[0] as $id) {
                        isset($this->ids[(int) $id]) && $this->found[(int) $id][$db.'.'.$table] = true;
                    }
                }
            }
        }
    }

    /** $own > 0：这是系统所在的企业，它自己的单据、明细、设计、历史不算「别处」 @param array<string, true> $records */
    private function mongo(string $db, int $own, array $records): void
    {
        foreach (array_keys($this->docs->collections($db)) as $c) {
            if (str_starts_with($c, 'system.') || ($own > 0 && str_starts_with($c, Catalog::prefix($own)))) {
                continue;
            }
            $isLines = $own > 0 && $c === 'form_instance_lines';
            foreach ($this->docs->raw($db, $c, $own > 0 && ! $isLines ? ['system_id' => ['$ne' => $own]] : []) as $bytes) {
                if (! str_contains($bytes, Files::DOMAIN)) {
                    continue;
                }
                if ($isLines && isset($records[(string) (\MongoDB\BSON\Document::fromBSON($bytes)->toPHP()->instance_id ?? '')])) {
                    continue;
                }
                $this->look($bytes, $db.'.'.$c);
            }
        }
    }

    private function look(string $text, string $where): void
    {
        if (preg_match_all(self::UUID, $text, $m) > 0) {
            foreach ($m[0] as $u) {
                $id = $this->uuids[strtolower($u)] ?? null;
                $id !== null && $this->found[$id][$where] = true;
            }
        }
    }

    /** 单独一条只读连接，结果一行行取，不把大表读进内存 */
    private function open(): void
    {
        $c = (array) config('database.connections.'.config('tenant.mysql_template_connection', 'mysql'));
        $c['options'] = ((array) ($c['options'] ?? [])) + [PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false];
        config(['database.connections.'.self::CONN => $c]);
        DB::purge(self::CONN);
        $this->conn()->unprepared('SET SESSION TRANSACTION READ ONLY');
        $this->conn()->unprepared('SET SESSION max_execution_time = 120000');
    }

    private function conn(): ConnectionInterface
    {
        return DB::connection(self::CONN);
    }
}
