<?php

namespace Jdy2\TenantKit\Merge3;

use Jdy2\TenantKit\Adapters\Ports\MigrationPort;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Security\MarketLinter;
use Jdy2\TenantKit\Support\Canonical;

/**
 * 数据迁移（二批，M3 §6.3 第 4 步）：执行包里 migrations/*.json 的 backfill / map_values / transform，经 E6 bulk-patch 写，
 * 每改一个值出一行 ins_migration_log（installation_id、instance_id、field、before、after），可据此逆向还原（rollbackRows）。
 *
 * 步骤格式（steps[]，字段一律用 code，表单用业务键）：
 *   {op: backfill,   form: "form:x", field: "code", value?: 常量, from_field?: "code", only_empty?: true}
 *   {op: map_values, form: "form:x", field: "code", map: {旧值: 新值}}
 *   {op: transform,  form: "form:x", field: "code", fn: <白名单>, args?: [...], to_field?: "code"}
 * transform 白名单：trim / upper / lower / prefix / suffix / replace / to_number / to_string / round / substr / default —— 不执行任何表达式或代码。
 *
 * plan() 是纯函数（选出 from→to 适用的迁移并校验）；execute() 才读写。
 */
final class MigrationExecutor
{
    public const OPS = ['backfill', 'map_values', 'transform'];

    public const FUNCTIONS = ['trim', 'upper', 'lower', 'prefix', 'suffix', 'replace', 'to_number', 'to_string', 'round', 'substr', 'default'];

    /**
     * @return array{steps: list<array<string, mixed>>, errors: list<string>, migrations: list<string>}
     */
    public function plan(PortablePackage $pkg, string $fromVersion, string $toVersion): array
    {
        $steps = [];
        $errors = [];
        $used = [];
        $migs = $pkg->ofType('migration');
        uasort($migs, static fn ($a, $b) => MarketLinter::semver((string) $a['data']['to']) <=> MarketLinter::semver((string) $b['data']['to']));
        foreach ($migs as $k => $m) {
            $d = (array) $m['data'];
            if (! self::matches((string) ($d['from'] ?? ''), $fromVersion) || MarketLinter::semver((string) ($d['to'] ?? '0.0.0')) > MarketLinter::semver($toVersion)) {
                continue;
            }
            $used[] = $k;
            foreach ((array) ($d['steps'] ?? []) as $i => $s) {
                $s = (array) $s;
                $form = is_array($s['form'] ?? null) ? (string) ($s['form']['$ref'] ?? '') : (string) ($s['form'] ?? '');
                $where = $k.' 第 '.($i + 1).' 步';
                if (! in_array($s['op'] ?? '', self::OPS, true)) {
                    $errors[] = $where.'：不支持的操作 '.($s['op'] ?? '');

                    continue;
                }
                if (! str_starts_with($form, 'form:') || ! $pkg->has($form)) {
                    $errors[] = $where.'：表单 '.$form.' 不在包里';

                    continue;
                }
                if (! is_string($s['field'] ?? null) || $s['field'] === '') {
                    $errors[] = $where.'：缺字段 code';

                    continue;
                }
                if ($s['op'] === 'transform' && ! in_array($s['fn'] ?? '', self::FUNCTIONS, true)) {
                    $errors[] = $where.'：transform 函数 '.($s['fn'] ?? '').' 不在白名单里';

                    continue;
                }
                if ($s['op'] === 'map_values' && ! is_array($s['map'] ?? null)) {
                    $errors[] = $where.'：map_values 缺 map';

                    continue;
                }
                $steps[] = ['migration' => $k, 'form' => $form] + $s;
            }
        }

        return ['steps' => $steps, 'errors' => $errors, 'migrations' => $used];
    }

    /**
     * @param  array<string, string>  $installed  业务键 → 真实逻辑键（form:x → col:N 由 col:x 取）
     * @param  callable  $fieldIds  fn(int $systemId, int $columnId): array<string code, string fieldId>（目标表单最新定义）
     * @param  array{batch?: int, dry_run?: bool}  $opt
     * @return array{log: list<array{installation_id: int, instance_id: string, field: string, before: mixed, after: mixed}>, patched: int, errors: list<string>}
     */
    public function execute(array $steps, array $installed, callable $fieldIds, MigrationPort $port, int $installationId, array $opt = []): array
    {
        $log = [];
        $errors = [];
        $patched = 0;
        $batch = max(1, (int) ($opt['batch'] ?? 200));
        $sysId = (int) substr((string) ($installed['sys'] ?? 'sys:0'), 4);
        foreach ($steps as $s) {
            $slug = substr((string) $s['form'], 5);
            $col = (int) substr((string) ($installed['col:'.$slug] ?? 'col:0'), 4);
            if ($col <= 0 || $sysId <= 0) {
                $errors[] = $s['migration'].'：表单 '.$s['form'].' 没有安装';

                continue;
            }
            $ids = $fieldIds($sysId, $col);
            $target = (string) ($s['to_field'] ?? $s['field']);
            $src = (string) ($s['from_field'] ?? $s['field']);
            if (! isset($ids[$target]) || ! isset($ids[$src])) {
                $errors[] = $s['migration'].'：表单 '.$s['form'].' 里没有字段 '.(! isset($ids[$target]) ? $target : $src);

                continue;
            }
            $cursor = null;
            do {
                $page = $port->listInstances($sysId, $col, array_values(array_unique([$ids[$target], $ids[$src]])), $cursor, $batch);
                $patches = [];
                foreach ($page['items'] as $row) {
                    $before = $row['values'][$ids[$target]] ?? null;
                    $srcVal = $row['values'][$ids[$src]] ?? null;
                    $after = $this->apply($s, $before, $srcVal);
                    if (Canonical::json($after) === Canonical::json($before)) {
                        continue;
                    }
                    $patches[] = ['id' => (string) $row['id'], 'values' => [$ids[$target] => $after]];
                    $log[] = ['installation_id' => $installationId, 'instance_id' => (string) $row['id'], 'field' => $target, 'before' => $before, 'after' => $after];
                }
                if ($patches !== [] && ! ($opt['dry_run'] ?? false)) {
                    try {
                        $patched += $port->bulkPatch($sysId, $col, $patches);
                    } catch (\Throwable $e) {
                        $errors[] = $s['migration'].'：写入失败 '.$e->getMessage();

                        break 2;
                    }
                }
                $cursor = $page['next'] ?? null;
            } while ($cursor !== null);
        }

        return ['log' => $log, 'patched' => $patched, 'errors' => $errors];
    }

    /**
     * 按迁移日志逆序还原（upgrade_rollback 用）：同一实例同一字段取最早的 before。
     *
     * @param  list<array{instance_id: string, field: string, before: mixed}>  $rows
     * @return int 还原的条数
     */
    public function rollbackRows(array $rows, int $systemId, int $columnId, callable $fieldIds, MigrationPort $port): int
    {
        $ids = $fieldIds($systemId, $columnId);
        $first = [];
        foreach ($rows as $r) {
            $k = $r['instance_id'].'|'.$r['field'];
            $first[$k] ??= $r;
        }
        $patches = [];
        foreach ($first as $r) {
            if (isset($ids[$r['field']])) {
                $patches[$r['instance_id']]['id'] = $r['instance_id'];
                $patches[$r['instance_id']]['values'][$ids[$r['field']]] = $r['before'];
            }
        }

        return $patches === [] ? 0 : $port->bulkPatch($systemId, $columnId, array_values($patches));
    }

    public function apply(array $s, mixed $cur, mixed $src): mixed
    {
        $empty = $cur === null || $cur === '' || $cur === [];
        switch ($s['op']) {
            case 'backfill':
                if (($s['only_empty'] ?? true) && ! $empty) {
                    return $cur;
                }

                return array_key_exists('value', $s) ? $s['value'] : $src;
            case 'map_values':
                $map = (array) $s['map'];
                if (is_array($cur)) {
                    return array_map(static fn ($v) => is_scalar($v) && array_key_exists((string) $v, $map) ? $map[(string) $v] : $v, $cur);
                }

                return is_scalar($cur) && array_key_exists((string) $cur, $map) ? $map[(string) $cur] : $cur;
            case 'transform':
                $v = isset($s['to_field']) ? $src : $cur;
                $a = array_values((array) ($s['args'] ?? []));
                if (is_array($v) && $s['fn'] !== 'default') {
                    return $cur;
                }

                return match ($s['fn']) {
                    'trim' => is_string($v) ? trim($v) : $v,
                    'upper' => is_string($v) ? mb_strtoupper($v) : $v,
                    'lower' => is_string($v) ? mb_strtolower($v) : $v,
                    'prefix' => $v === null ? null : (string) ($a[0] ?? '').$v,
                    'suffix' => $v === null ? null : $v.(string) ($a[0] ?? ''),
                    'replace' => is_string($v) ? str_replace((string) ($a[0] ?? ''), (string) ($a[1] ?? ''), $v) : $v,
                    'to_number' => is_numeric($v) ? $v + 0 : ($v === null || $v === '' ? null : $v),
                    'to_string' => $v === null ? null : (is_scalar($v) ? (string) $v : $v),
                    'round' => is_numeric($v) ? round((float) $v, (int) ($a[0] ?? 0)) : $v,
                    'substr' => is_string($v) ? mb_substr($v, (int) ($a[0] ?? 0), isset($a[1]) ? (int) $a[1] : null) : $v,
                    'default' => $v === null || $v === '' || $v === [] ? ($a[0] ?? null) : $v,
                    default => $v,
                };
        }

        return $cur;
    }

    /** from 支持 "1.2.0"、"1.x"、"1.2.x"、"*" */
    public static function matches(string $pattern, string $version): bool
    {
        if ($pattern === '*' || $pattern === '') {
            return true;
        }
        $p = explode('.', $pattern);
        $v = explode('.', $version);
        foreach ($p as $i => $part) {
            if ($part === 'x' || $part === '*') {
                return true;
            }
            if ((string) ((int) ($v[$i] ?? 0)) !== (string) (int) $part) {
                return false;
            }
        }

        return true;
    }
}
