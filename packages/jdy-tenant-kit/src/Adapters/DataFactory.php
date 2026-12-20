<?php

namespace Jdy2\TenantKit\Adapters;

use Jdy2\TenantKit\Adapters\Ports\DataFactoryPort;
use Jdy2\TenantKit\Portable\LocalizeException;

/**
 * 数据源 + 数据流（M3 §3.5「数据源 / 数据流」，kit 原来没有：中心库、P5 一期不随委托迁移）。
 *
 * 导出：
 *  - 数据源：listDataSources 里 source_code = cube_<包内系统>_<包内栏目> 的 → ds:<栏目 slug>（字段清单按 code 排序）；
 *  - 数据流：所有 input 节点都读包内数据源（或包内其他数据流）的 → df:<名称 slug>；
 *    **拒绝自定义 SQL 节点**（M3 §8.4，一期只允许可视化节点），命中报 DATAFLOW_SQL_NODE；
 *  - 看板里数据流输出字段的 fieldId（发布后才生成、跨企业不同）换成 {"$dffield": df:x, name: 字段名}，安装时按名回查
 *    （照 ai-service DataFlowBinder 的做法，04 §1.3）。
 * 安装（post 阶段，栏目建好之后）：数据源登记（已登记的取并集，undo 时恢复原字段清单）→ 数据流 save → publish → schedule；
 * 审核沙箱不开定时；定时间隔按企业套餐 min_schedule_minutes 收紧。
 */
final class DataFactory implements Adapter
{
    /** 允许的节点类型（study/14 §4.10 节点全集；没有 SQL 类） */
    public const NODE_TYPES = ['input', 'join', 'multi_join', 'union', 'aggregate', 'filter', 'field', 'row_filter', 'dedupe', 'output'];

    /** 定时预设 → 分钟 */
    public const PRESETS = ['every_5m' => 5, 'every_10m' => 10, 'every_30m' => 30, 'hourly' => 60, 'daily_1' => 1440, 'daily_2' => 1440, 'weekly_mon_1' => 10080];

    public function __construct(private readonly DataFactoryPort $port) {}

    public function type(): string
    {
        return 'dataflow';
    }

    public function phase(): string
    {
        return 'post';
    }

    public function batch(): int
    {
        return 1;
    }

    public function prepare(ExportContext $ctx): void
    {
        if (! in_array($ctx->kind(), ['system', 'template.form', 'template.dataflow'], true)) {
            return;
        }
        $only = array_map('intval', (array) ($ctx->options['dataflow_flows'] ?? []));
        foreach ($ctx->systemIds as $sys) {
            foreach ($this->port->listDataSources($sys) as $ds) {
                if (! preg_match('/^cube_(\d+)_(\d+)$/', (string) ($ds['source_code'] ?? ''), $m) || (int) $m[1] !== $sys || ! $ctx->hasColumn((int) $m[2])) {
                    continue;
                }
                $colBiz = (string) $ctx->scope->keys->known('col:'.$m[2]);
                $ctx->scope->keys->fixed('ds:'.$m[2], 'ds:'.substr($colBiz, 4));
                $ctx->raw['dataset'][(int) $m[2]] = $ds + ['_sys' => $sys];
            }
            $flows = [];
            foreach ($this->port->listFlows($sys) as $f) {
                $id = (int) ($f['id'] ?? 0);
                if ($id <= 0 || ($only !== [] && ! in_array($id, $only, true))) {
                    continue;
                }
                $full = $this->port->getFlow($sys, $id);
                if ($full !== null) {
                    $flows[$id] = $full + ['_sys' => $sys];
                }
            }
            // 只收「输入全在包内」的流；依赖别的流时迭代到不动点
            $keep = [];
            for ($changed = true; $changed;) {
                $changed = false;
                foreach ($flows as $id => $f) {
                    if (isset($keep[$id])) {
                        continue;
                    }
                    if ($this->inputsKnown($f, $ctx, $keep)) {
                        $keep[$id] = true;
                        $changed = true;
                    }
                }
            }
            foreach (array_keys($keep) as $id) {
                $f = $flows[$id];
                $bad = array_values(array_filter((array) ($f['nodes'] ?? []), fn ($n) => ! in_array((string) ($n['type'] ?? ''), self::NODE_TYPES, true) || $this->hasSql($n['config'] ?? [])));
                if ($bad !== [] && $ctx->scope->strict()) {
                    $ctx->scope->report->error('DATAFLOW_SQL_NODE', '数据流「'.($f['flow_name'] ?? $id).'」含自定义 SQL / 未知类型节点（'.implode('、', array_map(static fn ($n) => (string) ($n['type'] ?? '?'), $bad)).'），市场包只允许可视化节点', 'df:'.$id);

                    continue;
                }
                $ctx->scope->keys->assign('df:'.$id, 'df', (string) ($f['flow_name'] ?? $f['name'] ?? 'flow'.$id));
                $ctx->raw['dataflow'][$id] = $f;
            }
        }
    }

    private function inputsKnown(array $flow, ExportContext $ctx, array $keep): bool
    {
        $inputs = 0;
        foreach ((array) ($flow['nodes'] ?? []) as $n) {
            if (($n['type'] ?? '') !== 'input') {
                continue;
            }
            $inputs++;
            $code = (string) ($n['config']['dataset_code'] ?? '');
            if (preg_match('/^cube_(\d+)_(\d+)$/', $code, $m)) {
                if (! in_array((int) $m[1], $ctx->systemIds, true) || ! $ctx->hasColumn((int) $m[2])) {
                    return false;
                }
            } elseif (preg_match('/^data_factory:(\d+)$/', $code, $m)) {
                if (! isset($keep[(int) $m[1]])) {
                    return false;
                }
                // 依赖的流要先有键：编码时 data_factory:<id> 才换得成令牌
            } else {
                return false;
            }
        }

        return $inputs > 0;
    }

    private function hasSql(mixed $config): bool
    {
        if (! is_array($config)) {
            return false;
        }
        foreach ($config as $k => $v) {
            if (is_string($k) && preg_match('/(^|_)(sql|raw_sql|custom_sql|query_sql)$/i', $k) && $v !== null && $v !== '') {
                return true;
            }
            if (is_array($v) && $this->hasSql($v)) {
                return true;
            }
        }

        return false;
    }

    public function export(ExportContext $ctx): void
    {
        foreach ($ctx->raw['dataset'] ?? [] as $col => $ds) {
            $biz = (string) $ctx->scope->keys->known('ds:'.$col);
            $codes = [];
            foreach ((array) ($ds['fields'] ?? []) as $f) {
                $c = is_array($f) ? (string) ($f['field_code'] ?? '') : (string) $f;
                if ($c !== '') {
                    $codes[$c] = true;
                }
            }
            ksort($codes, SORT_STRING);
            $colBiz = (string) $ctx->scope->keys->known('col:'.$col);
            $data = [
                'column' => ['$ref' => $colBiz],
                'dataset_name' => (string) ($ds['dataset_name'] ?? $ds['menu_name'] ?? ''),
                'menu_name' => (string) ($ds['menu_name'] ?? $ds['dataset_name'] ?? ''),
                'fields' => array_map(static fn (string $c) => ['field_code' => $c], array_keys($codes)),
            ];
            $ctx->package->put($biz, 'dataset', $data['dataset_name'] !== '' ? $data['dataset_name'] : $biz, $colBiz, $data);
        }
        $ids = array_keys($ctx->raw['dataflow'] ?? []);
        sort($ids);
        foreach ($ids as $id) {
            $f = $ctx->raw['dataflow'][$id];
            $biz = (string) $ctx->scope->keys->known('df:'.$id);
            [$nodes, $edges] = self::normalizeGraph((array) ($f['nodes'] ?? []), (array) ($f['edges'] ?? []));
            $sched = (array) ($f['schedule'] ?? []);
            $data = [
                'name' => (string) ($f['flow_name'] ?? $f['name'] ?? ''),
                'nodes' => $ctx->refs->toPortable($nodes, $ctx->scope, $biz, true),
                'edges' => $edges,
                'schedule' => [
                    'is_enabled' => (bool) ($sched['is_enabled'] ?? false),
                    'preset_key' => isset($sched['preset_key']) ? (string) $sched['preset_key'] : null,
                    'cron_expression' => isset($sched['cron_expression']) && $sched['cron_expression'] !== '' ? (string) $sched['cron_expression'] : null,
                ],
            ];
            $ctx->package->put($biz, 'dataflow', $data['name'], 'sys', $data);
        }
    }

    /**
     * 画布去掉服务端 id，只留 client_id（边按 client_id 连）。
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array{from_client_id: string, to_client_id: string}>}
     */
    public static function normalizeGraph(array $nodes, array $edges): array
    {
        $cid = [];
        $out = [];
        foreach ($nodes as $i => $n) {
            $c = (string) ($n['client_id'] ?? ('n'.($n['id'] ?? $i)));
            if (isset($n['id'])) {
                $cid[(string) $n['id']] = $c;
            }
            $out[] = [
                'client_id' => $c,
                'type' => (string) ($n['type'] ?? ''),
                'name' => (string) ($n['name'] ?? ''),
                'pos_x' => (int) ($n['pos_x'] ?? 0),
                'pos_y' => (int) ($n['pos_y'] ?? 0),
                'config' => (array) ($n['config'] ?? []),
            ];
        }
        $e = [];
        foreach ($edges as $x) {
            $from = (string) ($x['from_client_id'] ?? $cid[(string) ($x['from_node_id'] ?? '')] ?? '');
            $to = (string) ($x['to_client_id'] ?? $cid[(string) ($x['to_node_id'] ?? '')] ?? '');
            if ($from !== '' && $to !== '') {
                $e[] = ['from_client_id' => $from, 'to_client_id' => $to];
            }
        }
        usort($e, static fn ($a, $b) => strcmp($a['from_client_id'].'>'.$a['to_client_id'], $b['from_client_id'].'>'.$b['to_client_id']));

        return [$out, $e];
    }

    public function install(InstallContext $ctx): void
    {
        $sys = $ctx->systemId;
        foreach ($ctx->package->ofType('dataset') as $biz => $o) {
            try {
                $d = $ctx->decode($o['data'], $biz);
                $col = (int) $d['column'];
                $codes = array_values(array_unique(array_map(static fn ($f) => (string) (is_array($f) ? $f['field_code'] : $f), (array) $d['fields'])));
                $prev = null;
                foreach ($this->port->listDataSources($sys) as $ds) {
                    if (($ds['source_code'] ?? '') === 'cube_'.$sys.'_'.$col) {
                        $prev = array_values(array_map(static fn ($f) => (string) (is_array($f) ? $f['field_code'] : $f), (array) ($ds['fields'] ?? [])));
                    }
                }
                // 重复登记 = 覆盖：目标表单已登记过（挂到已有表单的数据流模板）时取并集，不把企业原有流要的字段挤掉
                $all = $prev !== null ? array_values(array_unique(array_merge($prev, $codes))) : $codes;
                $code = $this->port->registerDataset($sys, $col, (string) $d['dataset_name'], (string) $d['menu_name'], $all);
                $ctx->installed[$biz] = 'ds:'.$col;
                $ctx->record(['adapter' => $this->type(), 'op' => 'dataset_registered', 'sys' => $sys, 'col' => $col, 'source_code' => $code, 'prev_fields' => $prev, 'name' => (string) $d['dataset_name']], '登记数据源「'.$d['dataset_name'].'」');
            } catch (\Throwable $e) {
                $ctx->fail('datasets', $biz, $e);
            }
        }
        $flows = $ctx->package->ofType('dataflow');
        $done = [];
        for ($round = 0; $round < count($flows) + 1; $round++) {
            foreach ($flows as $biz => $o) {
                if (isset($done[$biz])) {
                    continue;
                }
                $deps = array_filter(\Jdy2\TenantKit\Portable\PortablePackage::refsIn($o['data']['nodes']), static fn ($r) => str_starts_with($r, 'df:') && $r !== $biz);
                if (array_diff($deps, array_keys($ctx->installed)) !== [] && $round < count($flows)) {
                    continue;
                }
                $done[$biz] = true;
                try {
                    $nodes = $ctx->decode($o['data']['nodes'], $biz.'.nodes');
                    $id = $this->port->saveFlow($sys, (string) $o['data']['name'], $nodes, (array) $o['data']['edges']);
                    $ctx->installed[$biz] = 'df:'.$id;
                    $ctx->record(['adapter' => $this->type(), 'op' => 'flow_created', 'sys' => $sys, 'flow' => $id, 'name' => (string) $o['data']['name']], '新建数据流「'.$o['data']['name'].'」');
                    $this->port->publishFlow($sys, $id);
                    $sched = $this->schedule((array) $o['data']['schedule'], $ctx);
                    if ($sched !== null) {
                        $this->port->scheduleFlow($sys, $id, $sched);
                    }
                } catch (\Throwable $e) {
                    $ctx->fail('dataflows', $biz, $e);
                }
            }
        }
    }

    /** 安装时的定时：沙箱不开；按企业套餐最小间隔收紧（M3 §8.4「定时滥用」） */
    private function schedule(array $s, InstallContext $ctx): ?array
    {
        if (! ($s['is_enabled'] ?? false) || $ctx->sandbox()) {
            return null;
        }
        $min = (int) ($ctx->options['min_schedule_minutes'] ?? 0);
        $preset = $s['preset_key'] ?? null;
        if ($preset !== null && isset(self::PRESETS[$preset])) {
            if (self::PRESETS[$preset] < $min) {
                foreach (self::PRESETS as $k => $m) {
                    if ($m >= $min) {
                        $preset = $k;
                        break;
                    }
                }
            }

            return ['is_enabled' => true, 'preset_key' => $preset];
        }
        if (! empty($s['cron_expression'])) {
            // 自定义 cron 无法可靠算间隔：套餐有最小间隔要求时退回最近的预设
            if ($min > 0) {
                foreach (self::PRESETS as $k => $m) {
                    if ($m >= $min) {
                        return ['is_enabled' => true, 'preset_key' => $k];
                    }
                }
            }

            return ['is_enabled' => true, 'preset_key' => 'custom', 'cron_expression' => (string) $s['cron_expression']];
        }

        return null;
    }

    public function undo(array $entry): ?string
    {
        switch ($entry['op'] ?? '') {
            case 'flow_created':
                $this->port->deleteFlow((int) $entry['sys'], (int) $entry['flow']);

                return '删除数据流「'.($entry['name'] ?? $entry['flow']).'」';
            case 'dataset_registered':
                if (is_array($entry['prev_fields'] ?? null)) {
                    $this->port->registerDataset((int) $entry['sys'], (int) $entry['col'], (string) ($entry['name'] ?? ''), (string) ($entry['name'] ?? ''), $entry['prev_fields']);

                    return '数据源 '.$entry['source_code'].' 恢复原字段清单';
                }
                $this->port->deleteDataset((int) $entry['sys'], (string) $entry['source_code']);

                return '删除数据源 '.$entry['source_code'];
        }

        return null;
    }

    // ---------------------------------------------------------------- 看板字段（Portabilizer / PostInstaller 调）

    /** 看板 widget 里数据流输出字段 fieldId → {"$dffield": df:x, name}（导出，作用于已编码的 schema） */
    public static function abstractPageFields(array $schema): array
    {
        foreach ((array) ($schema['widgets'] ?? []) as $i => $w) {
            if (! is_array($w)) {
                continue;
            }
            $ds = $w['datasetId'] ?? $w['dataSource']['sourceId'] ?? '';
            if (! is_string($ds) || ! preg_match('/^data_factory:@@(df:[^@]+)@@$/', $ds, $m)) {
                continue;
            }
            if (isset($w['dataBinding']) && is_array($w['dataBinding'])) {
                $schema['widgets'][$i]['dataBinding'] = self::walkFields($w['dataBinding'], $m[1]);
            }
        }

        return $schema;
    }

    private static function walkFields(array $v, string $df): array
    {
        if (isset($v['fieldId'], $v['fieldName']) && is_string($v['fieldId']) && ! is_array($v['fieldName'])) {
            $v['fieldId'] = ['$dffield' => $df, 'name' => (string) $v['fieldName']];
        }
        foreach ($v as $k => $x) {
            if (is_array($x) && ! isset($x['$dffield'])) {
                $v[$k] = self::walkFields($x, $df);
            }
        }

        return $v;
    }

    /**
     * 安装：{"$dffield"} → 目标数据流发布后的输出字段 id（按名回查）。
     *
     * @param  callable(string $dfBiz): array<string, string>  $fieldsOf  业务键 → [字段名 => fieldId]
     */
    public static function bindPageFields(mixed $v, callable $fieldsOf, string $path = '$'): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (isset($v['$dffield']) && is_string($v['$dffield'])) {
            $map = $fieldsOf($v['$dffield']);
            $name = (string) ($v['name'] ?? '');
            if (! isset($map[$name])) {
                throw new LocalizeException('数据流 '.$v['$dffield'].' 没有输出字段「'.$name.'」', $v['$dffield'], $path);
            }

            return $map[$name];
        }
        foreach ($v as $k => $x) {
            $v[$k] = self::bindPageFields($x, $fieldsOf, $path.'.'.$k);
        }

        return $v;
    }

    /** PostInstaller 用的字段回查：业务键 → [名 => fieldId] */
    public function fieldsResolver(InstallContext $ctx): callable
    {
        $cache = [];

        return function (string $dfBiz) use ($ctx, &$cache): array {
            $id = $ctx->idOf($dfBiz);
            if ($id === null) {
                throw new LocalizeException('数据流 '.$dfBiz.' 没装上', $dfBiz);
            }
            if (! isset($cache[$id])) {
                $cache[$id] = [];
                foreach ($this->port->flowFields($ctx->systemId, $id) as $f) {
                    $cache[$id][(string) $f['fieldName']] = (string) $f['fieldId'];
                }
            }

            return $cache[$id];
        };
    }

    /** dftable:df:x → 物化表名 */
    public function tableResolver(InstallContext $ctx): callable
    {
        return function (string $token) use ($ctx): ?string {
            $id = $ctx->idOf(substr($token, strlen('dftable:')));

            return $id !== null ? $this->port->flowTable($ctx->systemId, $id) : null;
        };
    }
}
