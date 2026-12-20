<?php

namespace App\Http\Controllers;

use App\Jdy2\CustomerStats\FormsMongoStats;
use App\Jdy2\CustomerStats\StatsApi;
use App\Jdy2\CustomerStats\TenantProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * jdy2 overlay 新增文件（W3 客户统计，C0 §3.3）：表单与记录的只读统计 + 最新发布版字段表。
 *
 * 只 COUNT / MAX / information_schema / Mongo dbStats；**不读** Mongo form_instances / form_instance_lines（记录正文）。
 * 表名兼容两套：旧单表（form_designer_definitions / form_instances_index，forms 现状）与 B1 分表
 * （system_<app>_form_definitions / system_<app>_form_instances_index）；两种都在就合计。懒建表不在按 0。
 */
class Jdy2CustomerStatsController extends Controller
{
    private const LEGACY_DEFS = 'form_designer_definitions';

    private const LEGACY_INDEX = 'form_instances_index';

    private const LEGACY_SCHEMAS = 'form_designer_schemas';

    private const INVENTORY_LIMIT = 2000;

    /** 字段 specialSettings 里允许带出的「定义」键（默认值、公式结果、成员范围名单等一律不带） */
    private const SETTING_KEYS = ['format', 'precision', 'numberFormat', 'maxCount', 'maxSizeMB', 'allowedTypes', 'maxLength', 'rows',
        'sourceMode', 'sourceSystemId', 'sourceColumnId', 'sourceDefinitionId', 'sourceFormName', 'direction', 'addable', 'deletable'];

    public function __construct(
        private readonly TenantProbe $probe,
        private readonly FormsMongoStats $mongo,
    ) {}

    public function batch(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        try {
            $this->probe->load($ids);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库信息暂时取不到', 503);
        }
        $out = [];
        $errors = [];
        foreach ($ids as $cid) {
            try {
                $out[$cid] = $this->summary($cid);
            } catch (Throwable $e) {
                report($e);
                $out[$cid] = array_map(fn () => null, $this->blank());
                $out[$cid]['tenant_db'] = $this->probe->exists($cid);
                $errors[$cid] = 'TENANT_DB_ERROR';
            }
        }

        return StatsApi::batch('forms', $out, $errors);
    }

    /** @return array<string, mixed> */
    private function blank(): array
    {
        return [
            'tenant_db' => false,
            'forms_total' => 0,          // 有定义的表单栏目数（定义表按栏目去重；含流程表单）
            'records_total' => 0,        // 记录索引行，status ≠ deleted
            'records_30d' => 0,          // 近 30 天（含今天，北京时间）新建
            'last_record_at' => null,
            'mongo_mb' => 0.0,           // Mongo 租户库 dataSize + indexSize；Mongo 连不上 null
            // C0 之外的补充键
            'forms_published' => 0,      // 有定义且在租户 form_publish（company-service 写，仪表盘 / 聚合等也在这张表）里已发布的表单栏目数
            'definition_versions' => 0,  // 定义版本行数（每次保存一行）
            'records_deleted' => 0,
            'drafts' => 0,
        ];
    }

    private function since30(): string
    {
        return Carbon::now('Asia/Shanghai')->startOfDay()->subDays(29)->setTimezone((string) config('app.timezone', 'UTC'))->toDateTimeString();
    }

    /** @return array<string, mixed> */
    private function summary(int $cid): array
    {
        $out = $this->blank();
        $out['tenant_db'] = $this->probe->exists($cid);
        if (! $out['tenant_db']) {
            $out['mongo_mb'] = 0.0;

            return $out;
        }
        foreach ($this->tables($cid, 'defs') as $t) {
            $out['definition_versions'] += $this->probe->count($cid, $t);
            $out['forms_total'] += (int) $this->probe->table($cid, $t)->distinct()->count('column_id');
        }
        $since = $this->since30();
        $last = null;
        foreach ($this->tables($cid, 'index') as $t) {
            foreach ($this->probe->table($cid, $t)->selectRaw('status, COUNT(*) AS c')->groupBy('status')->get() as $r) {
                $status = (string) $r->status;
                if ($status === 'deleted') {
                    $out['records_deleted'] += (int) $r->c;
                } else {
                    $out['records_total'] += (int) $r->c;
                    if ($status === 'draft') {
                        $out['drafts'] += (int) $r->c;
                    }
                }
            }
            $alive = fn () => $this->probe->table($cid, $t)->where(fn ($w) => $w->where('status', '<>', 'deleted')->orWhereNull('status'));
            $out['records_30d'] += (int) $alive()->where('created_at', '>=', $since)->count();
            $max = $alive()->max('created_at');
            if ($max !== null && ($last === null || (string) $max > (string) $last)) {
                $last = $max;
            }
        }
        $out['last_record_at'] = StatsApi::iso($last);
        if ($this->probe->hasTable($cid, 'form_publish')) {
            $formCols = [];
            foreach ($this->tables($cid, 'defs') as $t) {
                foreach ($this->probe->table($cid, $t)->distinct()->pluck('column_id') as $c) {
                    $formCols[(int) $c] = true;
                }
            }
            foreach (array_chunk(array_keys($formCols), 1000) as $chunk) {
                $out['forms_published'] += (int) $this->probe->table($cid, 'form_publish')->where('status', 1)->whereIn('column_id', $chunk)->distinct()->count('column_id');
            }
        }
        $out['mongo_mb'] = StatsApi::mb($this->mongo->dbBytes($this->probe->schema($cid)));

        return $out;
    }

    /** @return list<string> 旧单表在前，B1 分表按系统号 */
    private function tables(int $cid, string $kind): array
    {
        $prefix = preg_quote((string) config('tenant.app_table_prefix', 'system_'), '/');
        [$legacy, $suffix] = $kind === 'defs' ? [self::LEGACY_DEFS, 'form_definitions'] : [self::LEGACY_INDEX, 'form_instances_index'];
        $tables = $this->probe->tablesMatching($cid, '/^'.$prefix.'\d+_'.$suffix.'$/');
        if ($this->probe->hasTable($cid, $legacy)) {
            array_unshift($tables, $legacy);
        }

        return $tables;
    }

    public function inventory(int $cid): JsonResponse
    {
        $limit = max(1, (int) (config('jdy2_customer_stats.inventory_limit') ?: self::INVENTORY_LIMIT));
        try {
            $this->probe->load([$cid]);
            $summary = $this->summary($cid);
            $columns = [];
            if ($summary['tenant_db']) {
                $since = $this->since30();
                foreach ($this->tables($cid, 'defs') as $t) {
                    foreach ($this->probe->table($cid, $t)->selectRaw('column_id, COUNT(*) AS versions, MAX(updated_at) AS updated_at')->groupBy('column_id')->get() as $r) {
                        $col = &$this->col($columns, (int) $r->column_id);
                        $col['versions'] += (int) $r->versions;
                        $col['updated_at'] = $this->maxTime($col['updated_at'], $r->updated_at);
                        unset($col);
                    }
                }
                foreach ($this->tables($cid, 'index') as $t) {
                    $alive = fn () => $this->probe->table($cid, $t)->where(fn ($w) => $w->where('status', '<>', 'deleted')->orWhereNull('status'));
                    foreach ($alive()->selectRaw('column_id, COUNT(*) AS c, MAX(created_at) AS last_at')->groupBy('column_id')->get() as $r) {
                        $col = &$this->col($columns, (int) $r->column_id);
                        $col['records'] += (int) $r->c;
                        $col['last_record_at'] = $this->maxTime($col['last_record_at'], $r->last_at);
                        unset($col);
                    }
                    foreach ($alive()->where('created_at', '>=', $since)->selectRaw('column_id, COUNT(*) AS c')->groupBy('column_id')->get() as $r) {
                        $col = &$this->col($columns, (int) $r->column_id);
                        $col['records_30d'] += (int) $r->c;
                        unset($col);
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库暂时取不到', 503);
        }
        ksort($columns);
        $truncated = count($columns) > $limit;
        $outCols = [];
        foreach (array_slice($columns, 0, $limit, true) as $id => $c) {
            $c['last_record_at'] = StatsApi::iso($c['last_record_at']);
            $c['updated_at'] = StatsApi::iso($c['updated_at']);
            $outCols[(string) $id] = $c;
        }

        return StatsApi::ok('forms', [
            'company_id' => $cid,
            'summary' => $summary,
            'columns' => (object) $outCols,
            'truncated' => $truncated,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @return array<string, mixed>
     */
    private function &col(array &$columns, int $id): array
    {
        if (! isset($columns[$id])) {
            $columns[$id] = ['records' => 0, 'records_30d' => 0, 'versions' => 0, 'last_record_at' => null, 'updated_at' => null];
        }

        return $columns[$id];
    }

    private function maxTime(mixed $a, mixed $b): mixed
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return (string) $b > (string) $a ? $b : $a;
    }

    /**
     * 最新发布版的字段表：租户 form_publish（company-service 写）里该栏目已发布的 definition_id；没有发布记录用最新定义。
     * 字段只给 key / label / type / 必填等定义属性，子表字段收进 sub_fields；默认值、公式文本、成员范围名单不出。
     */
    public function schema(int $cid, int $colId): JsonResponse
    {
        try {
            $this->probe->load([$cid]);
            if (! $this->probe->exists($cid)) {
                return StatsApi::error('NOT_FOUND', '定义不存在', 404);
            }
            $published = null; // 发布行（definition_id 常为 null = 跟随最新；旧数据里也可能指向别的栏目，必须同栏目校验）
            if ($this->probe->hasTable($cid, 'form_publish')) {
                $published = $this->probe->table($cid, 'form_publish')->where('column_id', $colId)->where('status', 1)
                    ->orderByDesc('published_at')->orderByDesc('id')->first(['definition_id', 'version', 'published_at']);
            }
            $def = null;
            $defTable = null;
            $tables = $this->tables($cid, 'defs');
            // ① 发布表指向的那一版
            if ($published !== null && (int) $published->definition_id > 0) {
                foreach ($tables as $t) {
                    $row = $this->probe->table($cid, $t)->where('column_id', $colId)->where('id', (int) $published->definition_id)->first();
                    if ($row !== null) {
                        [$def, $defTable] = [$row, $t];
                        break;
                    }
                }
            }
            // ② 没有发布记录（或发布表指向的版本找不到）：该栏目最新保存的一版
            if ($def === null) {
                foreach ($tables as $t) {
                    $row = $this->probe->table($cid, $t)->where('column_id', $colId)->orderByDesc('id')->first();
                    if ($row !== null) {
                        [$def, $defTable] = [$row, $t];
                        break;
                    }
                }
            }
            if ($def === null || (string) ($def->mongo_object_id ?? '') === '') {
                return StatsApi::error('NOT_FOUND', '定义不存在', 404);
            }
            $collection = $defTable === self::LEGACY_DEFS
                ? self::LEGACY_SCHEMAS
                : (string) config('tenant.app_table_prefix', 'system_').(int) $def->system_id.'_form_schemas';
            $doc = $this->mongo->schemaDocument($this->probe->schema($cid), $collection, (string) $def->mongo_object_id);
            if ($doc === null) {
                return StatsApi::error('NOT_FOUND', '定义不存在', 404);
            }
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '表单定义暂时取不到', 503);
        }

        $schema = is_array($doc['schema'] ?? null) ? $doc['schema'] : [];
        $form = is_array($schema['formSchema'] ?? null) ? $schema['formSchema'] : [];
        $fields = is_array($schema['fieldSchema'] ?? null) ? array_values(array_filter($schema['fieldSchema'], 'is_array')) : [];
        // 版本号 = 该栏目第几次保存的定义（定义表里的 version 列恒为 1，不可当真）
        $version = $this->probe->table($cid, (string) $defTable)->where('column_id', $colId)->where('id', '<=', (int) $def->id)->count();

        $definition = [
            'version' => $version,
            'definition_id' => (int) $def->id,
            'published' => $published !== null,
            'published_at' => StatsApi::iso($published->published_at ?? null),
            'publish_version' => $published !== null ? (int) ($published->version ?? 0) : null,
            'fields' => $this->fieldTree($fields),
            'layout' => array_filter([
                'title' => isset($form['title']) && is_string($form['title']) ? $form['title'] : null,
                'layout_mode' => isset($form['layoutMode']) && is_scalar($form['layoutMode']) ? $form['layoutMode'] : null,
            ], fn ($v) => $v !== null),
        ];

        return StatsApi::definition('forms', $cid, 'form_schema', $colId,
            (string) ($def->title ?? ($form['title'] ?? '')) ?: null, $def->updated_at ?? null,
            StatsApi::maskSecrets($definition), ['system_id' => (int) ($def->system_id ?? 0)]);
    }

    /**
     * 扁平字段数组（parentId 成树）→ 顶层字段 + 子表 sub_fields。布局容器（无 code 的分组 / 分栏 / 分割线）本身不出，但其中的字段照常带出。
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private function fieldTree(array $fields): array
    {
        $byId = [];
        foreach ($fields as $f) {
            if (isset($f['id']) && is_scalar($f['id'])) {
                $byId[(string) $f['id']] = $f;
            }
        }
        $subformOf = function (array $f) use ($byId): ?string {
            $seen = 0;
            $p = $f['parentId'] ?? null;
            while (is_scalar($p) && (string) $p !== '' && isset($byId[(string) $p]) && $seen++ < 20) {
                if (($byId[(string) $p]['type'] ?? null) === 'subform') {
                    return (string) $p;
                }
                $p = $byId[(string) $p]['parentId'] ?? null;
            }

            return null;
        };
        usort($fields, fn ($a, $b) => ((float) ($a['order'] ?? 0)) <=> ((float) ($b['order'] ?? 0)));

        $top = [];
        $subs = [];
        foreach ($fields as $f) {
            $code = isset($f['code']) && is_scalar($f['code']) ? (string) $f['code'] : '';
            if ($code === '' && ($f['type'] ?? null) !== 'subform') {
                continue; // 布局容器 / 分割线等
            }
            $one = $this->field($f);
            $parent = $subformOf($f);
            if ($parent !== null) {
                $subs[$parent][] = $one;
            } else {
                $top[] = $one;
            }
        }
        foreach ($top as &$t) {
            if ($t['type'] === 'subform') {
                $t['sub_fields'] = $subs[$t['id']] ?? [];
            }
        }
        unset($t);

        return $top;
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    private function field(array $f): array
    {
        $s = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
        $out = [
            'id' => isset($f['id']) && is_scalar($f['id']) ? (string) $f['id'] : null,
            'key' => isset($f['code']) && is_scalar($f['code']) ? (string) $f['code'] : null,
            'label' => isset($f['label']) && is_scalar($f['label']) ? (string) $f['label'] : null,
            'type' => isset($f['type']) && is_scalar($f['type']) ? (string) $f['type'] : null,
            'type_label' => isset($f['typeLabel']) && is_scalar($f['typeLabel']) ? (string) $f['typeLabel'] : null,
            'required' => (bool) ($f['required'] ?? false),
            'readonly' => (bool) ($f['readonly'] ?? false),
            'visible' => array_key_exists('visible', $f) ? (bool) $f['visible'] : true,
            'description' => isset($f['description']) && is_string($f['description']) && $f['description'] !== '' ? mb_substr($f['description'], 0, 200) : null,
            'has_default' => (isset($s['defaultValue']) && $s['defaultValue'] !== '' && $s['defaultValue'] !== []) || ! empty($s['defaultFormulaText']) || ! empty($s['defaultLinkage']),
            'has_formula' => ! empty($s['formulaText']) || ! empty($s['formulaMode']),
        ];
        if (is_array($s['options'] ?? null)) {
            $opts = [];
            foreach ($s['options'] as $o) {
                if (is_array($o)) {
                    $opts[] = array_filter(['label' => isset($o['label']) && is_scalar($o['label']) ? (string) $o['label'] : null,
                        'value' => isset($o['value']) && is_scalar($o['value']) ? (string) $o['value'] : null], fn ($v) => $v !== null);
                } elseif (is_scalar($o)) {
                    $opts[] = ['label' => (string) $o, 'value' => (string) $o];
                }
            }
            $out['options'] = $opts;
        }
        $settings = [];
        foreach (self::SETTING_KEYS as $k) {
            if (array_key_exists($k, $s) && (is_scalar($s[$k]) || (is_array($s[$k]) && array_is_list($s[$k]) && count(array_filter($s[$k], 'is_scalar')) === count($s[$k])))) {
                $settings[$k] = $s[$k];
            }
        }
        if ($settings !== []) {
            $out['settings'] = $settings;
        }

        return $out;
    }
}
