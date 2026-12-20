<?php

namespace App\Pipeline;

use App\Llm\ChatRequest;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsSystem;
use App\Pm\Emitter;
use App\Pm\Llm;
use App\Proto\ProtoSpec;
use Illuminate\Support\Str;

/**
 * 代码规格：计划书 JSON + 已批准原型的规格（实体 / 字段 / 页面 / 权限 / 角色）→
 *   每个实体的表（列 / 类型 / 索引）、接口清单（方法 / 路径 / 权限点 / 是否套数据范围 / 幂等）、状态机、单据号规则、
 *   权限点的默认角色映射（hardsys.json permissions[].default）。
 * 一次 JSON 调用（阶段 code_spec），然后程序校验补全：模型漏的接口按 CRUD + 状态流转补齐，漏的权限点按接口引用补齐，
 * 字段类型只认白名单。生成器（BackendWriter / FrontendWriter）只看这份规格，不再看计划书原文。
 */
final class CodeSpec
{
    public const FIELD_TYPES = ['string', 'text', 'integer', 'decimal', 'date', 'datetime', 'bool', 'enum', 'user', 'dept', 'attachment', 'json'];

    /** 原型字段类型 → 代码字段类型 */
    private const PROTO_TYPE_MAP = ['number' => 'integer', 'money' => 'decimal'];

    /** base-kit 约定的系统列：模型不要再声明 */
    public const SYSTEM_COLUMNS = ['id', 'version', 'created_by', 'dept_id', 'created_at', 'updated_at'];

    public function __construct(private readonly Llm $llm, private readonly Emitter $emit) {}

    /**
     * @param  array<string, mixed>  $protoSpec
     * @return array<string, mixed>
     */
    public function build(HsPmSession $s, HsSystem $system, HsPlan $plan, array $protoSpec): array
    {
        $json = fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $data = (array) $plan->data;
        $sys = <<<'SYS'
你是后端架构师。把《系统计划书》与已批准的「原型规格」压成一份可直接生成 Laravel 代码的「代码规格」JSON。只输出 JSON，不要解释。
结构：
{"entities":[{"key":"hazard","name":"隐患","table":"hazards","model":"Hazard","controller":"HazardsController","route_prefix":"hazards",
  "fields":[{"key":"title","label":"标题","type":"string|text|integer|decimal|date|datetime|bool|enum|user|dept|attachment|json","length":120,"nullable":false,"default":null,"options":[{"value":"open","label":"待整改"}],"index":false,"unique":false}],
  "doc_no":{"field":"no","prefix":"YH"},
  "state_machine":{"field":"status","states":[{"value":"reported","label":"待整改","tag":"warning"}],"transitions":[{"action":"rectify","label":"提交整改","from":["reported","rejected"],"to":"rectified","permission":"hazard.rectify","fields":["rectify_measure"]}]},
  "log_table":"hazard_logs",
  "endpoints":[{"method":"GET|POST|PUT|DELETE","path":"/hazards","action":"index","permission":"hazard.view","scope":true,"idempotent":false,"label":"列表","description":"筛选 keyword/status/level，分页"}],
  "pages":["hazards","review"]}],
 "permissions":[{"key":"hazard.view","label":"查看隐患","default":{"levels":["super_admin","admin","employee"],"data_scope":{"employee":"dept","admin":"all"}}}]}
硬规则：
- 实体来自原型规格 entities（key 保持不变），表名英文蛇形复数，模型名大驼峰单数，控制器 {模型复数}Controller，路由前缀同表名。
- 字段不要写 id / version / created_by / dept_id / created_at / updated_at（base-kit 约定列，程序自动加）。user 类型字段同时生成 {key}_id 与 {key}_name 两列由程序处理，你只写一个 type=user 的字段。
- 每个实体至少：GET 列表（permission=查看权限点，scope=true）、GET /{id} 详情、POST 新建（idempotent=true）、PUT /{id} 修改（乐观锁 version）；有状态机的每个 transition 一个 POST /{prefix}/{id}/{action}（idempotent=true，permission=该流转的权限点）。
- 权限点来自原型规格 permissions（key 不变），每个给 default：levels 里写哪些平台级别默认可用，data_scope 写 employee / admin 的默认范围（self|dept|all）；复查 / 审批类权限默认只给 admin。
- 路径只用 [a-z0-9_-/{}]，action 用小写英文；endpoint 的 label / description 中文，description 具体到筛选条件、校验、业务判断（给写代码的模型看）。
SYS;
        $parts = [
            "## 系统\n名称：{$system->name}\nslug：{$system->slug}",
            "## 原型规格（entities / permissions / roles / pages）\n".$json([
                'entities' => array_map(fn (array $e): array => array_intersect_key($e, array_flip(['key', 'name', 'fields'])), (array) ($protoSpec['entities'] ?? [])),
                'permissions' => $protoSpec['permissions'] ?? [],
                'roles' => array_map(fn (array $r): array => array_intersect_key($r, array_flip(['key', 'name', 'level', 'data_scope', 'permissions'])), (array) ($protoSpec['roles'] ?? [])),
                'pages' => array_map(fn (array $p): array => array_intersect_key($p, array_flip(['key', 'title', 'kind', 'entity', 'permission', 'actions', 'description'])), (array) ($protoSpec['pages'] ?? [])),
            ]),
            "## 计划书 JSON（节选：entities / flows）\n".$json(array_intersect_key($data, array_flip(['entities', 'flows']))),
        ];
        $this->emit->log($s, '流水线：提炼代码规格');
        $raw = $this->llm->json($s, 'code_spec', ChatRequest::prompt(implode("\n\n", $parts), $sys)->with(['maxTokens' => 32000, 'effort' => 'high']), 'primary', 'code_spec');

        return self::normalize($raw, $protoSpec, $system->name, $system->slug);
    }

    /**
     * 程序校验补全。能修就修、修不了就扔；最后保证每个原型实体都有表、有 CRUD 接口，每个被引用的权限点都声明了。
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $proto
     * @return array<string, mixed>
     */
    public static function normalize(array $raw, array $proto, string $systemName, string $slug): array
    {
        $spec = [
            'system' => ['name' => $systemName, 'slug' => $slug],
            'entities' => [], 'permissions' => [], 'menus' => [], 'roles' => [],
        ];
        $permLabels = [];
        foreach ((array) ($proto['permissions'] ?? []) as $p) {
            if (is_array($p) && is_string($p['key'] ?? null)) {
                $permLabels[$p['key']] = (string) ($p['label'] ?? $p['key']);
            }
        }
        $protoEntities = [];
        foreach ((array) ($proto['entities'] ?? []) as $e) {
            if (is_array($e) && is_string($e['key'] ?? null)) {
                $protoEntities[$e['key']] = $e;
            }
        }
        $protoPages = array_values(array_filter((array) ($proto['pages'] ?? []), fn ($p): bool => is_array($p) && isset($p['key'])));

        // ---- 实体：以原型实体为准，模型的输出按 key 对上
        $rawEntities = [];
        foreach ((array) ($raw['entities'] ?? []) as $e) {
            if (is_array($e) && is_string($e['key'] ?? null)) {
                $rawEntities[ProtoSpec::key($e['key'], '_')] = $e;
            }
        }
        $usedPerms = [];
        foreach ($protoEntities as $key => $pe) {
            $re = $rawEntities[$key] ?? [];
            $spec['entities'][] = self::entity($key, $pe, $re, $protoPages, $permLabels, $usedPerms);
        }
        // 模型多出来的实体（计划书里有、原型没画的）也收，但要有字段
        foreach ($rawEntities as $key => $re) {
            if (isset($protoEntities[$key]) || ! is_array($re['fields'] ?? null) || $re['fields'] === []) {
                continue;
            }
            $spec['entities'][] = self::entity($key, ['key' => $key, 'name' => (string) ($re['name'] ?? $key), 'fields' => $re['fields']], $re, $protoPages, $permLabels, $usedPerms);
        }

        // ---- 权限点：原型的全部 + 接口引用到的；default 由模型给，缺了按级别兜底
        $rawPerms = [];
        foreach ((array) ($raw['permissions'] ?? []) as $p) {
            if (is_array($p) && is_string($p['key'] ?? null)) {
                $rawPerms[$p['key']] = $p;
            }
        }
        foreach ($protoPages as $pg) {
            if (is_string($pg['permission'] ?? null)) {
                $usedPerms[$pg['permission']] = true;
            }
            foreach ((array) ($pg['actions'] ?? []) as $a) {
                if (is_array($a) && is_string($a['permission'] ?? null)) {
                    $usedPerms[$a['permission']] = true;
                }
            }
        }
        $allPermKeys = array_values(array_unique(array_merge(array_keys($permLabels), array_keys($usedPerms))));
        foreach ($allPermKeys as $k) {
            $k = ProtoSpec::key($k, '.');
            if ($k === '' || ! str_contains($k, '.')) {
                continue;
            }
            $rp = $rawPerms[$k] ?? [];
            $levels = array_values(array_intersect(array_map('strval', (array) (($rp['default'] ?? [])['levels'] ?? [])), ProtoSpec::LEVELS));
            $reviewLike = preg_match('/\.(review|approve|audit|close|manage|settings?|stats?|delete)$/', $k) === 1;
            if ($levels === []) {
                $levels = $reviewLike ? ['super_admin', 'admin'] : ['super_admin', 'admin', 'employee'];
            }
            if (! in_array('super_admin', $levels, true)) {
                array_unshift($levels, 'super_admin');
            }
            $scope = [];
            foreach ((array) (($rp['default'] ?? [])['data_scope'] ?? []) as $lvl => $sc) {
                if (in_array($lvl, ['employee', 'admin'], true) && in_array($sc, ProtoSpec::SCOPES, true)) {
                    $scope[$lvl] = $sc;
                }
            }
            if (in_array('admin', $levels, true) && ! isset($scope['admin'])) {
                $scope['admin'] = 'all';
            }
            if (in_array('employee', $levels, true) && ! isset($scope['employee'])) {
                $scope['employee'] = str_ends_with($k, '.report') || str_ends_with($k, '.create') ? 'self' : 'dept';
            }
            $spec['permissions'][] = ['key' => $k, 'label' => mb_substr(trim((string) ($rp['label'] ?? $permLabels[$k] ?? $k)), 0, 40) ?: $k, 'default' => ['levels' => $levels, 'data_scope' => (object) $scope]];
        }
        if ($spec['permissions'] === []) {
            $spec['permissions'][] = ['key' => "{$slug}.view", 'label' => '查看', 'default' => ['levels' => ProtoSpec::LEVELS, 'data_scope' => (object) ['employee' => 'dept', 'admin' => 'all']]];
        }

        // ---- 菜单 / 角色：直接沿用原型
        $spec['menus'] = array_values(array_map(fn (array $m): array => array_intersect_key($m, array_flip(['key', 'title', 'path', 'icon', 'permission'])), array_filter((array) ($proto['menus'] ?? []), 'is_array')));
        $spec['roles'] = array_values(array_map(fn (array $r): array => array_intersect_key($r, array_flip(['key', 'name', 'level', 'data_scope', 'permissions'])), array_filter((array) ($proto['roles'] ?? []), 'is_array')));

        return $spec;
    }

    /**
     * @param  array<string, mixed>  $pe  原型实体
     * @param  array<string, mixed>  $re  模型给的实体
     * @param  list<array<string, mixed>>  $pages
     * @param  array<string, string>  $permLabels
     * @param  array<string, bool>  $usedPerms
     * @return array<string, mixed>
     */
    private static function entity(string $key, array $pe, array $re, array $pages, array $permLabels, array &$usedPerms): array
    {
        $name = mb_substr(trim((string) ($re['name'] ?? $pe['name'] ?? $key)), 0, 40) ?: $key;
        $table = ProtoSpec::key((string) ($re['table'] ?? Str::plural($key)), '_') ?: Str::plural($key);
        $model = preg_replace('/[^A-Za-z0-9]/', '', (string) ($re['model'] ?? '')) ?: Str::studly(Str::singular($key));
        $model = ucfirst($model);
        $controller = preg_replace('/[^A-Za-z0-9]/', '', (string) ($re['controller'] ?? '')) ?: Str::studly(Str::plural($key)).'Controller';
        if (! str_ends_with($controller, 'Controller')) {
            $controller .= 'Controller';
        }
        $prefix = trim(ProtoSpec::key((string) ($re['route_prefix'] ?? $table), '-'), '-') ?: $table;

        // 字段：原型字段为底，模型可以改类型 / 长度 / 可空 / 加索引 / 加字段
        $fields = [];
        $rawFields = [];
        foreach ((array) ($re['fields'] ?? []) as $f) {
            if (is_array($f) && is_string($f['key'] ?? null)) {
                $rawFields[ProtoSpec::key($f['key'], '_')] = $f;
            }
        }
        $seen = [];
        $pushField = function (string $fk, array $pf, array $rf) use (&$fields, &$seen): void {
            if ($fk === '' || isset($seen[$fk]) || in_array($fk, self::SYSTEM_COLUMNS, true)) {
                return;
            }
            $type = (string) ($rf['type'] ?? $pf['type'] ?? 'string');
            $type = self::PROTO_TYPE_MAP[$type] ?? $type;
            if (! in_array($type, self::FIELD_TYPES, true)) {
                $type = 'string';
            }
            $options = [];
            foreach ((array) ($rf['options'] ?? $pf['options'] ?? []) as $o) {
                if (is_array($o) && isset($o['value'])) {
                    $options[] = ['value' => (string) $o['value'], 'label' => (string) ($o['label'] ?? $o['value']), 'tag' => in_array($o['tag'] ?? '', ['success', 'warning', 'danger', 'info', 'primary'], true) ? $o['tag'] : ''];
                }
            }
            if ($type === 'enum' && $options === []) {
                $type = 'string';
            }
            $seen[$fk] = true;
            $fields[] = [
                'key' => $fk, 'label' => mb_substr(trim((string) ($rf['label'] ?? $pf['label'] ?? $fk)), 0, 40) ?: $fk, 'type' => $type,
                'length' => $type === 'string' ? max(8, min(1000, (int) ($rf['length'] ?? 120))) : null,
                'nullable' => array_key_exists('nullable', $rf) ? (bool) $rf['nullable'] : ! in_array($fk, ['title', 'name', 'no'], true),
                'default' => is_scalar($rf['default'] ?? null) ? $rf['default'] : null,
                'options' => $options,
                'index' => (bool) ($rf['index'] ?? ($type === 'enum' || $type === 'dept' || $type === 'user')),
                'unique' => (bool) ($rf['unique'] ?? false),
            ];
        };
        foreach ((array) ($pe['fields'] ?? []) as $pf) {
            if (is_array($pf) && is_string($pf['key'] ?? null)) {
                $fk = ProtoSpec::key($pf['key'], '_');
                $pushField($fk, $pf, $rawFields[$fk] ?? []);
            }
        }
        foreach ($rawFields as $fk => $rf) {
            $pushField($fk, [], $rf);
        }
        if ($fields === []) {
            $fields[] = ['key' => 'title', 'label' => '标题', 'type' => 'string', 'length' => 120, 'nullable' => false, 'default' => null, 'options' => [], 'index' => false, 'unique' => false];
        }
        $fieldKeys = array_column($fields, 'key');

        // 单据号
        $docNo = null;
        $dn = $re['doc_no'] ?? null;
        $noField = is_array($dn) && is_string($dn['field'] ?? null) ? ProtoSpec::key($dn['field'], '_') : (in_array('no', $fieldKeys, true) ? 'no' : (in_array('code', $fieldKeys, true) ? 'code' : null));
        if ($noField !== null && in_array($noField, $fieldKeys, true)) {
            $prefix2 = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) (is_array($dn) ? ($dn['prefix'] ?? '') : '')) ?: '');
            $docNo = ['field' => $noField, 'prefix' => $prefix2 !== '' ? substr($prefix2, 0, 4) : strtoupper(substr($model, 0, 2))];
        }

        // 状态机
        $sm = null;
        $rsm = is_array($re['state_machine'] ?? null) ? $re['state_machine'] : null;
        $statusField = $rsm !== null && is_string($rsm['field'] ?? null) ? ProtoSpec::key($rsm['field'], '_') : (in_array('status', $fieldKeys, true) ? 'status' : null);
        if ($statusField !== null && in_array($statusField, $fieldKeys, true)) {
            $fieldIdx = array_search($statusField, $fieldKeys, true);
            $states = [];
            foreach ((array) ($rsm['states'] ?? $fields[$fieldIdx]['options']) as $st) {
                if (is_array($st) && isset($st['value'])) {
                    $states[(string) $st['value']] = ['value' => (string) $st['value'], 'label' => (string) ($st['label'] ?? $st['value']), 'tag' => in_array($st['tag'] ?? '', ['success', 'warning', 'danger', 'info', 'primary'], true) ? $st['tag'] : ''];
                }
            }
            if ($states === [] && $fields[$fieldIdx]['options'] !== []) {
                foreach ($fields[$fieldIdx]['options'] as $o) {
                    $states[$o['value']] = $o;
                }
            }
            $transitions = [];
            foreach ((array) ($rsm['transitions'] ?? []) as $t) {
                if (! is_array($t) || ! is_string($t['action'] ?? null) || ! isset($states[(string) ($t['to'] ?? '')])) {
                    continue;
                }
                $action = ProtoSpec::key($t['action'], '-');
                if ($action === '' || in_array($action, ['index', 'show', 'store', 'update', 'destroy'], true)) {
                    continue;
                }
                $from = array_values(array_filter(array_map('strval', (array) ($t['from'] ?? [])), fn (string $v): bool => isset($states[$v])));
                $perm = is_string($t['permission'] ?? null) ? ProtoSpec::key($t['permission'], '.') : '';
                if ($perm !== '') {
                    $usedPerms[$perm] = true;
                }
                $transitions[] = ['action' => $action, 'label' => mb_substr(trim((string) ($t['label'] ?? $action)), 0, 20) ?: $action, 'from' => $from, 'to' => (string) $t['to'], 'permission' => $perm !== '' ? $perm : null,
                    'fields' => array_values(array_filter(array_map(fn ($v): string => ProtoSpec::key((string) $v, '_'), (array) ($t['fields'] ?? [])), fn (string $v): bool => in_array($v, $fieldKeys, true)))];
            }
            if ($states !== []) {
                // 状态字段的 options 与状态机保持一致
                $fields[$fieldIdx]['type'] = 'enum';
                $fields[$fieldIdx]['options'] = array_values($states);
                $fields[$fieldIdx]['index'] = true;
                $fields[$fieldIdx]['default'] ??= array_key_first($states);
                $sm = ['field' => $statusField, 'states' => array_values($states), 'transitions' => $transitions];
            }
        }

        // 接口：模型给的 + 程序补 CRUD / 流转
        $viewPerm = self::firstPerm($permLabels, $key, ['view', 'list', 'read']) ?? array_key_first($permLabels);
        $createPerm = self::firstPerm($permLabels, $key, ['report', 'create', 'add', 'submit', 'new']) ?? $viewPerm;
        $endpoints = [];
        $have = [];
        $add = function (array $ep) use (&$endpoints, &$have, &$usedPerms): void {
            $k = $ep['method'].' '.$ep['path'];
            if (isset($have[$k])) {
                return;
            }
            $have[$k] = true;
            if ($ep['permission'] !== null) {
                $usedPerms[$ep['permission']] = true;
            }
            $endpoints[] = $ep;
        };
        foreach ((array) ($re['endpoints'] ?? []) as $ep) {
            if (! is_array($ep) || ! is_string($ep['path'] ?? null)) {
                continue;
            }
            $method = strtoupper((string) ($ep['method'] ?? 'GET'));
            if (! in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true)) {
                continue;
            }
            $path = '/'.trim(preg_replace('#[^a-z0-9_\-/{}]#', '', strtolower($ep['path'])) ?? '', '/');
            if ($path === '/' || ! str_starts_with($path, "/{$prefix}")) {
                $path = "/{$prefix}".($path === '/' ? '' : $path);
            }
            $action = preg_replace('/[^A-Za-z0-9]/', '', (string) ($ep['action'] ?? '')) ?: 'index';
            $perm = is_string($ep['permission'] ?? null) && $ep['permission'] !== '' ? ProtoSpec::key($ep['permission'], '.') : null;
            $add(['method' => $method, 'path' => $path, 'action' => lcfirst($action), 'permission' => $perm, 'scope' => (bool) ($ep['scope'] ?? ($method === 'GET')),
                'idempotent' => (bool) ($ep['idempotent'] ?? ($method !== 'GET')), 'label' => mb_substr(trim((string) ($ep['label'] ?? $action)), 0, 20) ?: $action,
                'description' => mb_substr(trim((string) ($ep['description'] ?? '')), 0, 400)]);
        }
        $add(['method' => 'GET', 'path' => "/{$prefix}", 'action' => 'index', 'permission' => $viewPerm, 'scope' => true, 'idempotent' => false, 'label' => '列表', 'description' => '分页列表：keyword 对标题类字段模糊，枚举字段精确（逗号分隔任一），按数据范围过滤']);
        $add(['method' => 'GET', 'path' => "/{$prefix}/{id}", 'action' => 'show', 'permission' => $viewPerm, 'scope' => true, 'idempotent' => false, 'label' => '详情', 'description' => '单条详情（含日志）；不在范围内 403']);
        $add(['method' => 'POST', 'path' => "/{$prefix}", 'action' => 'store', 'permission' => $createPerm, 'scope' => false, 'idempotent' => true, 'label' => '新建', 'description' => '校验必填；单据号 Hs::nextNo；created_by / dept_id 取当前人；审计']);
        $add(['method' => 'PUT', 'path' => "/{$prefix}/{id}", 'action' => 'update', 'permission' => $createPerm, 'scope' => true, 'idempotent' => false, 'label' => '修改', 'description' => '乐观锁 version 必填；只允许改基本信息；审计']);
        if ($sm !== null) {
            foreach ($sm['transitions'] as $t) {
                $add(['method' => 'POST', 'path' => "/{$prefix}/{id}/{$t['action']}", 'action' => Str::camel($t['action']), 'permission' => $t['permission'] ?? $viewPerm, 'scope' => true, 'idempotent' => true,
                    'label' => $t['label'], 'description' => '状态 '.implode('/', $t['from'])." → {$t['to']}；version 必填；写日志与审计".($t['fields'] !== [] ? '；字段：'.implode(', ', $t['fields']) : '')]);
            }
        }

        $pageKeys = array_values(array_filter(array_map(fn (array $p): string => (string) $p['key'], array_filter($pages, fn (array $p): bool => ($p['entity'] ?? null) === $key))));

        return [
            'key' => $key, 'name' => $name, 'table' => $table, 'model' => $model, 'controller' => $controller, 'route_prefix' => $prefix,
            'fields' => $fields, 'scope_user_column' => 'created_by', 'scope_dept_column' => 'dept_id',
            'doc_no' => $docNo, 'state_machine' => $sm,
            'log_table' => $sm !== null ? (ProtoSpec::key((string) ($re['log_table'] ?? Str::singular($table).'_logs'), '_') ?: Str::singular($table).'_logs') : null,
            'endpoints' => $endpoints, 'pages' => $pageKeys,
        ];
    }

    /** @param array<string, string> $permLabels  @param list<string> $suffixes */
    private static function firstPerm(array $permLabels, string $entityKey, array $suffixes): ?string
    {
        foreach ($suffixes as $sfx) {
            foreach (array_keys($permLabels) as $k) {
                if (str_starts_with($k, $entityKey.'.') && str_ends_with($k, '.'.$sfx)) {
                    return $k;
                }
            }
        }
        foreach ($suffixes as $sfx) {
            foreach (array_keys($permLabels) as $k) {
                if (str_ends_with($k, '.'.$sfx)) {
                    return $k;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $spec  @return array<string, mixed>|null */
    public static function entityByKey(array $spec, string $key): ?array
    {
        foreach ((array) ($spec['entities'] ?? []) as $e) {
            if (($e['key'] ?? null) === $key) {
                return $e;
            }
        }

        return null;
    }

    /** 全部接口（带实体 key） @param array<string, mixed> $spec  @return list<array<string, mixed>> */
    public static function endpoints(array $spec): array
    {
        $out = [];
        foreach ((array) ($spec['entities'] ?? []) as $e) {
            foreach ((array) ($e['endpoints'] ?? []) as $ep) {
                $out[] = $ep + ['entity' => $e['key'], 'controller' => $e['controller']];
            }
        }

        return $out;
    }
}
