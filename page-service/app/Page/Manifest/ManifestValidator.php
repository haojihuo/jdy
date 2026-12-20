<?php

namespace App\Page\Manifest;

use App\Page\Access\DataScope;
use App\Page\Platform\CompanyClient;
use App\Page\Platform\DataFactoryClient;
use App\Page\Platform\FormsClient;

/**
 * 检查数据清单，并把它换成取数时用的样子（resolved）。
 *
 * 清单是页面的权限边界：页面代码只能按名字要清单里写了的数据源，只拿得到写了的字段，
 * 固定条件（where）和「当前访问者」条件在服务端加、页面去不掉，页面能传的参数只有 params 里登记的。
 * 所以这里一处都不能松：不认识的键、不存在的字段、对不上的比较方式，全部当错误报出来。
 *
 * 清单的写法（docs/sdk.md 里有完整说明）：
 *   { "sources": [ {
 *       "key": "hazards",
 *       "from": {"form": [系统号, 栏目号]}  或  {"flow": 数据流号},
 *       "fields": ["location", "risk_level"],
 *       "where":  [{"field": "risk_level", "eq": "重大"}, {"field": "rectifier", "eq": "$me"}],
 *       "params": {"keyword": {"like": ["location", "description"]}, "level": {"eq": "risk_level"}, "sort": ["report_time"]},
 *       "sort":   {"field": "report_time", "dir": "desc"},
 *       "page_size": 20
 *   } ],
 *     "data_scope": "viewer",   ← 总条数按谁的范围算（viewer / all，见 DataScope）；记录本身永远按查看人
 *     "actions": [] }      ← 这一期必须是空的
 */
final class ManifestValidator
{
    /** 固定条件能用的比较 */
    private const WHERE_OPS = ['eq', 'ne', 'in', 'like', 'gt', 'gte', 'lt', 'lte', 'empty', 'not_empty'];

    /** 页面参数能用的比较：只有等于和包含 */
    private const PARAM_OPS = ['eq', 'like'];

    /** 「当前访问者」的几种写法 → 取访问者的哪一项 */
    public const ME = ['$me' => 'member', '$me.name' => 'name', '$me.dept' => 'dept', '$me.dept_name' => 'dept_name'];

    /** 不能当参数名用的（翻页、排序是固定的参数） */
    private const RESERVED_PARAMS = ['page', 'page_size', 'order'];

    /** @var list<array{path: string, message: string}> */
    private array $errors = [];

    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly DataFactoryClient $flows,
    ) {}

    /**
     * @param  int  $systemId  页面所在的系统：数据源只能是这个系统里的
     * @param  int  $actorUserId  存清单的人（管理员）：用他的身份问表单的发布信息，没有设计权限问不到
     * @return array{errors: list<array{path: string, message: string}>, resolved: array{sources: list<array<string, mixed>>, actions: list<mixed>}}
     */
    public function validate(mixed $manifest, int $systemId, int $actorUserId): array
    {
        $this->errors = [];
        $resolved = ['sources' => [], 'actions' => []];

        if (! is_array($manifest) || ($manifest !== [] && array_is_list($manifest))) {
            $this->error('', '数据清单必须是一个对象，形如 {"sources": [...]}');

            return ['errors' => $this->errors, 'resolved' => $resolved];
        }
        foreach (array_keys($manifest) as $key) {
            if (! in_array($key, ['sources', 'actions', 'data_scope'], true)) {
                $this->error((string) $key, '清单里不认识这个键（只有 sources、actions 和 data_scope）');
            }
        }

        if (array_key_exists('data_scope', $manifest)) {
            if (in_array($manifest['data_scope'], [DataScope::VIEWER, DataScope::ALL], true)) {
                $resolved['data_scope'] = $manifest['data_scope'];
            } else {
                $this->error('data_scope', 'data_scope 只能是 viewer（总条数按查看人的权限算）或 all（按全部数据算）');
            }
        }

        // 动作这一期不做：位置留着，写了就拒绝
        if (array_key_exists('actions', $manifest) && $manifest['actions'] !== [] && $manifest['actions'] !== null) {
            $this->error('actions', '动作（actions）下一期才有，这一期的清单里不能写');
        }

        $sources = $manifest['sources'] ?? [];
        if (! is_array($sources) || ($sources !== [] && ! array_is_list($sources))) {
            $this->error('sources', 'sources 必须是一个数组');

            return ['errors' => $this->errors, 'resolved' => $resolved];
        }
        if (count($sources) > (int) config('page.max_sources')) {
            $this->error('sources', '数据源太多了，最多 '.config('page.max_sources').' 个');

            return ['errors' => $this->errors, 'resolved' => $resolved];
        }

        $columns = null;
        $seen = [];
        foreach ($sources as $i => $source) {
            $path = "sources[{$i}]";
            if (! is_array($source) || array_is_list($source)) {
                $this->error($path, '每个数据源必须是一个对象');

                continue;
            }
            $key = $source['key'] ?? null;
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) !== 1) {
                $this->error("{$path}.key", '数据源的名字（key）要小写字母开头，只含小写字母、数字、下划线，最长 32 个字符');

                continue;
            }
            $path = "sources[{$i}]（{$key}）";
            if (isset($seen[$key])) {
                $this->error($path, "数据源的名字 {$key} 重复了");

                continue;
            }
            $seen[$key] = true;
            foreach (array_keys($source) as $k) {
                if (! in_array($k, ['key', 'from', 'fields', 'where', 'params', 'sort', 'page_size'], true)) {
                    $this->error("{$path}.{$k}", '数据源里不认识这个键（只有 key、from、fields、where、params、sort、page_size）');
                }
            }

            $from = $source['from'] ?? null;
            if (! is_array($from) || count($from) !== 1 || ! (isset($from['form']) || isset($from['flow']))) {
                $this->error("{$path}.from", 'from 要写成 {"form": [系统号, 栏目号]} 或 {"flow": 数据流号}');

                continue;
            }

            $before = count($this->errors);
            if (isset($from['form'])) {
                $columns ??= $this->company->columns($actorUserId, $systemId) ?? [];
                $base = $this->formSource($path, $from['form'], $systemId, $actorUserId, $columns);
            } else {
                $base = $this->flowSource($path, $from['flow'], $systemId);
            }
            if ($base === null) {
                continue;
            }
            $one = $this->finish($path, $key, $source, $base);
            if (count($this->errors) === $before) {
                $resolved['sources'][] = $one;
            }
        }

        if ($this->errors !== []) {
            $resolved['sources'] = [];
        }

        return ['errors' => $this->errors, 'resolved' => $resolved];
    }

    /**
     * 一个数据源能用哪些字段（给写页面的人和 AI 查，写清单之前先看）。$from 的写法和清单里的 from 一样，
     * 过的是和存清单时同一套检查：别的系统的、没发布的、没有设计权限的，这里同样看不到。
     *
     * @return array{errors: list<array{path: string, message: string}>, source: array{kind: string, label: string, fields: list<array{name: string, label: string, type: string}>}|null}
     */
    public function describe(mixed $from, int $systemId, int $actorUserId): array
    {
        $this->errors = [];
        $base = null;
        if (! is_array($from) || count($from) !== 1 || ! (isset($from['form']) || isset($from['flow']))) {
            $this->error('from', 'from 要写成 {"form": [系统号, 栏目号]} 或 {"flow": 数据流号}');
        } elseif (isset($from['form'])) {
            $base = $this->formSource('source', $from['form'], $systemId, $actorUserId, $this->company->columns($actorUserId, $systemId) ?? []);
        } else {
            $base = $this->flowSource('source', $from['flow'], $systemId);
        }
        if ($base === null) {
            return ['errors' => $this->errors, 'source' => null];
        }
        $fields = [];
        $seen = [];
        foreach ($base['catalog'] as $f) {
            // 表单字段用 id 和存储标识都找得到同一个：只列一次（先登记的是 id）
            if (isset($seen[$f['code']])) {
                continue;
            }
            $seen[$f['code']] = true;
            $fields[] = ['name' => $f['name'], 'label' => $f['label'], 'type' => $f['kind']];
        }

        return ['errors' => [], 'source' => ['kind' => $base['kind'], 'label' => (string) $base['label'], 'fields' => $fields]];
    }

    /**
     * 表单数据源：栏目要在这个系统里、是表单或流程表单、已发布，存清单的人要有它的设计权限。
     *
     * @param  array<int, array{name: string, node_type: string}>  $columns
     * @return array<string, mixed>|null
     */
    private function formSource(string $path, mixed $ref, int $systemId, int $actorUserId, array $columns): ?array
    {
        if (! is_array($ref) || ! array_is_list($ref) || count($ref) !== 2 || ! $this->isPositiveInt($ref[0]) || ! $this->isPositiveInt($ref[1])) {
            $this->error("{$path}.from", 'form 要写成 [系统号, 栏目号]，两个都是正整数');

            return null;
        }
        [$sys, $col] = [(int) $ref[0], (int) $ref[1]];
        if ($sys !== $systemId) {
            $this->error("{$path}.from", "只能用本系统（{$systemId}）里的表单，不能用系统 {$sys} 的");

            return null;
        }
        $column = $columns[$col] ?? null;
        if ($column === null || ! in_array($column['node_type'], ['form', 'flow_form'], true)) {
            $this->error("{$path}.from", "系统 {$sys} 里没有栏目 {$col}，或者它不是表单");

            return null;
        }
        $state = $this->company->publishState($actorUserId, $sys, $col);
        $definitionId = $state['definition_id'];
        if ($definitionId === null) {
            $this->error("{$path}.from", match ($state['problem']) {
                'forbidden' => "你没有表单「{$column['name']}」的设计权限，不能把它放进页面，请联系企业超级管理员",
                'unpublished' => "表单「{$column['name']}」还没有发布，请先在栏目里点「发布表单」",
                'no_definition' => "表单「{$column['name']}」还没有保存过字段，请先在表单设计里保存",
                default => "暂时问不到表单「{$column['name']}」的发布情况，请稍后再试",
            });

            return null;
        }
        $scope = $this->forms->definitionScope($sys, $definitionId);
        $schema = $this->forms->fieldSchema($sys, $definitionId);
        if ($scope === null || $schema === null || $scope['system_id'] !== $sys || $scope['column_id'] !== $col) {
            $this->error("{$path}.from", "读不到表单「{$column['name']}」的字段，请稍后再试");

            return null;
        }

        return [
            'kind' => 'form',
            'system_id' => $sys,
            'column_id' => $col,
            'definition_id' => $definitionId,
            'label' => $column['name'],
            'catalog' => $this->formCatalog($schema),
        ];
    }

    /**
     * 数据流数据源：数据流要在这个系统里、已发布、跑出过结果（datafactory 按企业 + 系统找，别处的找不到）。
     *
     * @return array<string, mixed>|null
     */
    private function flowSource(string $path, mixed $ref, int $systemId): ?array
    {
        if (is_array($ref) && array_is_list($ref) && count($ref) === 2 && $this->isPositiveInt($ref[0]) && $this->isPositiveInt($ref[1])) {
            if ((int) $ref[0] !== $systemId) {
                $this->error("{$path}.from", "只能用本系统（{$systemId}）里的数据流，不能用系统 {$ref[0]} 的");

                return null;
            }
            $ref = $ref[1];
        }
        if (! $this->isPositiveInt($ref)) {
            $this->error("{$path}.from", 'flow 要写成数据流号（正整数），或者 [系统号, 数据流号]');

            return null;
        }
        $flowId = (int) $ref;
        $info = $this->flows->fields($systemId, $flowId);
        if ($info === null) {
            $this->error("{$path}.from", "本系统里没有数据流 {$flowId}，或者它没有发布、还没有跑出结果");

            return null;
        }
        $catalog = [];
        foreach ($info['fields'] as $f) {
            $entry = ['name' => $f['code'], 'code' => $f['code'], 'label' => $f['label'], 'type' => $f['type'], 'kind' => FieldKinds::ofFlowType($f['type'])];
            $catalog[$f['code']] = $entry;
        }

        return [
            'kind' => 'flow',
            'system_id' => $systemId,
            'flow_id' => $flowId,
            'label' => $info['name'],
            'catalog' => $catalog,
        ];
    }

    /**
     * 表单主表里装数据的字段。清单里可以用字段的 id，也可以用它的存储标识（code）；记录里的值是按 code 存的。
     *
     * @param  list<array<string, mixed>>  $schema
     * @return array<string, array{name: string, code: string, label: string, type: string, kind: string}>
     */
    private function formCatalog(array $schema): array
    {
        $types = [];
        foreach ($schema as $f) {
            if (isset($f['id'])) {
                $types[(string) $f['id']] = (string) ($f['type'] ?? '');
            }
        }
        $catalog = [];
        foreach ($schema as $f) {
            if (! isset($f['id'])) {
                continue;
            }
            $id = (string) $f['id'];
            $type = (string) ($f['type'] ?? '');
            $parent = isset($f['parentId']) && $f['parentId'] !== null && $f['parentId'] !== '' ? (string) $f['parentId'] : null;
            // 子表里的列这一期不给（一条记录一行，子表要另外的取法）
            if ($parent !== null && ($types[$parent] ?? '') === 'subform') {
                continue;
            }
            if (in_array($type, FieldKinds::FORM_NON_DATA, true)) {
                continue;
            }
            $code = trim((string) ($f['code'] ?? '')) !== '' ? trim((string) $f['code']) : $id;
            // 存储标识要拼进查询条件的路径：带点、带 $ 的不收
            if (preg_match('/^[^.$\s]{1,128}$/u', $code) !== 1) {
                continue;
            }
            $entry = ['name' => $id, 'code' => $code, 'label' => (string) ($f['label'] ?? $id), 'type' => $type, 'kind' => FieldKinds::ofFormType($type)];
            $catalog[$id] = $entry;
            // 用 code 也找得到；id 和 code 撞名时以 id 为准
            $catalog[$code] ??= ['name' => $code] + $entry;
        }

        return $catalog;
    }

    /**
     * 字段、固定条件、参数、排序、每页条数。
     *
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function finish(string $path, string $key, array $source, array $base): array
    {
        $catalog = $base['catalog'];
        $isForm = $base['kind'] === 'form';
        unset($base['catalog']);

        // ---- 字段 ----
        $fields = [];
        $raw = $source['fields'] ?? null;
        if ($raw === null && ! $isForm) {
            // 数据流不写 fields 就是全部字段
            $raw = array_keys($catalog);
        }
        if (! is_array($raw) || $raw === [] || ! array_is_list($raw)) {
            $this->error("{$path}.fields", $isForm ? 'fields 必须写，列出页面要用的字段' : 'fields 要么不写（全部字段），要么是字段的数组');
            $raw = [];
        }
        if (count($raw) > (int) config('page.max_fields_per_source')) {
            $this->error("{$path}.fields", '字段太多了，最多 '.config('page.max_fields_per_source').' 个');
            $raw = [];
        }
        $seen = [];
        foreach ($raw as $name) {
            $field = is_string($name) ? ($catalog[$name] ?? null) : null;
            if ($field === null) {
                $this->error("{$path}.fields", ($isForm ? '表单主表里' : '数据流的结果里').'没有字段「'.$this->show($name).'」');

                continue;
            }
            if (isset($seen[$field['code']])) {
                $this->error("{$path}.fields", "字段「{$name}」写了两遍");

                continue;
            }
            $seen[$field['code']] = true;
            $fields[] = $field;
        }

        // ---- 固定条件 ----
        $where = [];
        $usesMe = false;
        $rawWhere = $source['where'] ?? [];
        if (! is_array($rawWhere) || ($rawWhere !== [] && ! array_is_list($rawWhere))) {
            $this->error("{$path}.where", 'where 必须是条件的数组');
            $rawWhere = [];
        }
        if (count($rawWhere) > (int) config('page.max_where')) {
            $this->error("{$path}.where", '固定条件太多了，最多 '.config('page.max_where').' 条');
            $rawWhere = [];
        }
        foreach ($rawWhere as $j => $cond) {
            $one = $this->condition("{$path}.where[{$j}]", $cond, $catalog, $isForm);
            if ($one !== null) {
                $usesMe = $usesMe || isset($one['me']);
                $where[] = $one;
            }
        }

        // ---- 页面能传的参数 ----
        $params = [];
        $sortable = [];
        $rawParams = $source['params'] ?? [];
        if (! is_array($rawParams) || ($rawParams !== [] && array_is_list($rawParams))) {
            $this->error("{$path}.params", 'params 必须是一个对象：参数名 → 怎么用');
            $rawParams = [];
        }
        if (count($rawParams) > (int) config('page.max_params')) {
            $this->error("{$path}.params", '参数太多了，最多 '.config('page.max_params').' 个');
            $rawParams = [];
        }
        $multiLike = 0;
        foreach ($rawParams as $name => $spec) {
            $p = "{$path}.params.{$name}";
            if (! is_string($name) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name) !== 1) {
                $this->error($p, '参数名要小写字母开头，只含小写字母、数字、下划线');

                continue;
            }
            if ($name === 'sort') {
                // sort 是固定的写法：列出页面可以按哪些字段排序
                if (! is_array($spec) || $spec === [] || ! array_is_list($spec)) {
                    $this->error($p, 'sort 要写成可以排序的字段的数组');

                    continue;
                }
                foreach ($spec as $fieldName) {
                    $field = $this->comparable($p, $fieldName, $catalog, '排序');
                    if ($field !== null) {
                        $sortable[$field['name']] = $field;
                    }
                }

                continue;
            }
            if (in_array($name, self::RESERVED_PARAMS, true)) {
                $this->error($p, "{$name} 是固定的参数（翻页、排序方向），不用在 params 里写");

                continue;
            }
            if (! is_array($spec) || count($spec) !== 1 || ! in_array((string) array_key_first($spec), self::PARAM_OPS, true)) {
                $this->error($p, '参数只能写成 {"eq": "字段"} 或 {"like": "字段"}（like 可以给几个字段：任何一个包含就算）');

                continue;
            }
            $op = (string) array_key_first($spec);
            $names = is_array($spec[$op]) ? $spec[$op] : [$spec[$op]];
            if ($names === [] || ! array_is_list($names) || ($op === 'eq' && count($names) !== 1) || count($names) > 8) {
                $this->error($p, $op === 'eq' ? 'eq 只能对一个字段' : 'like 最多对 8 个字段');

                continue;
            }
            $targets = [];
            foreach ($names as $fieldName) {
                $field = $this->comparable($p, $fieldName, $catalog, $op === 'like' ? '包含' : '等于');
                if ($field === null) {
                    continue 2;
                }
                if ($op === 'like' && $field['kind'] !== FieldKinds::TEXT) {
                    $this->error($p, "「{$field['name']}」不是文字字段，不能用包含");

                    continue 2;
                }
                if ($op === 'eq' && ! in_array($field['kind'], [FieldKinds::TEXT, FieldKinds::NUMBER, FieldKinds::DATE], true)) {
                    $this->error($p, "「{$field['name']}」是成员 / 部门字段，页面参数不能直接比（要按当前访问者筛选，在 where 里写 \$me）");

                    continue 2;
                }
                $targets[] = $field;
            }
            if ($op === 'like' && count($targets) > 1 && ++$multiLike > 1) {
                $this->error($p, '一个数据源里只能有一个「在几个字段里搜」的参数');

                continue;
            }
            $params[$name] = ['op' => $op, 'fields' => $targets];
        }

        // ---- 缺省排序 ----
        $sort = null;
        if (array_key_exists('sort', $source) && $source['sort'] !== null) {
            $rawSort = $source['sort'];
            if (! is_array($rawSort) || ! is_string($rawSort['field'] ?? null) || array_diff(array_keys($rawSort), ['field', 'dir']) !== []) {
                $this->error("{$path}.sort", 'sort 要写成 {"field": "字段", "dir": "asc 或 desc"}');
            } else {
                $dir = $rawSort['dir'] ?? 'asc';
                $field = $this->comparable("{$path}.sort", $rawSort['field'], $catalog, '排序');
                if (! in_array($dir, ['asc', 'desc'], true)) {
                    $this->error("{$path}.sort", 'dir 只能是 asc 或 desc');
                } elseif ($field !== null) {
                    $sort = $field + ['dir' => $dir];
                }
            }
        }

        // ---- 每页条数 ----
        $pageSize = (int) config('page.default_page_size');
        if (array_key_exists('page_size', $source)) {
            if (! $this->isPositiveInt($source['page_size']) || (int) $source['page_size'] > (int) config('page.max_page_size')) {
                $this->error("{$path}.page_size", 'page_size 要是 1 到 '.config('page.max_page_size').' 的整数');
            } else {
                $pageSize = (int) $source['page_size'];
            }
        }

        return ['key' => $key] + $base + [
            'fields' => $fields,
            'where' => $where,
            'params' => $params,
            'sortable' => array_values($sortable),
            'sort' => $sort,
            'page_size' => $pageSize,
            'uses_me' => $usesMe,
        ];
    }

    /**
     * 一条固定条件：{"field": "x", "eq": 值}。值写成 $me / $me.name / $me.dept / $me.dept_name 就是「当前访问者」。
     *
     * @param  array<string, array<string, string>>  $catalog
     * @return array<string, mixed>|null
     */
    private function condition(string $path, mixed $cond, array $catalog, bool $isForm): ?array
    {
        if (! is_array($cond) || array_is_list($cond) || count($cond) !== 2 || ! is_string($cond['field'] ?? null)) {
            $this->error($path, '条件要写成 {"field": "字段", "eq": 值}，一条只写一种比较');

            return null;
        }
        $op = (string) array_key_first(array_diff_key($cond, ['field' => true]));
        if (! in_array($op, self::WHERE_OPS, true)) {
            $this->error($path, "不认识比较方式「{$op}」（能用的：".implode('、', self::WHERE_OPS).'）');

            return null;
        }
        $field = $catalog[$cond['field']] ?? null;
        if ($field === null) {
            $this->error($path, ($isForm ? '表单主表里' : '数据流的结果里').'没有字段「'.$cond['field'].'」');

            return null;
        }
        $kind = $field['kind'];
        $value = $cond[$op];
        $out = ['name' => $field['name'], 'code' => $field['code'], 'kind' => $kind, 'op' => $op];

        if ($kind === FieldKinds::FILE && ! in_array($op, ['empty', 'not_empty'], true)) {
            $this->error($path, "「{$field['name']}」是图片 / 附件，只能判断有没有（empty / not_empty）");

            return null;
        }
        if (in_array($op, ['empty', 'not_empty'], true)) {
            if ($value !== true) {
                $this->error($path, "{$op} 的值写 true");

                return null;
            }

            return $out + ['value' => true];
        }

        // 当前访问者
        if (is_string($value) && str_starts_with($value, '$')) {
            $me = self::ME[$value] ?? null;
            if ($me === null) {
                $this->error($path, "不认识「{$value}」（能用的：".implode('、', array_keys(self::ME)).'）');

                return null;
            }
            if (! in_array($op, ['eq', 'ne'], true)) {
                $this->error($path, '当前访问者只能用 eq 或 ne 比');

                return null;
            }
            $need = match ($me) {
                'member' => FieldKinds::MEMBER,
                'dept' => FieldKinds::DEPARTMENT,
                default => FieldKinds::TEXT,
            };
            if ($kind !== $need) {
                $this->error($path, match ($me) {
                    'member' => "\$me 只能和成员字段比，「{$field['name']}」不是（文字字段里存的是姓名，用 \$me.name）",
                    'dept' => "\$me.dept 只能和部门字段比，「{$field['name']}」不是（文字字段里存的是部门名，用 \$me.dept_name）",
                    default => "{$value} 只能和文字字段比，「{$field['name']}」不是",
                });

                return null;
            }

            return $out + ['me' => $me];
        }

        if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && ! in_array($kind, [FieldKinds::NUMBER, FieldKinds::DATE], true)) {
            $this->error($path, "比大小只能用在数字、日期字段上，「{$field['name']}」不是");

            return null;
        }
        if ($op === 'like' && $kind !== FieldKinds::TEXT) {
            $this->error($path, "包含只能用在文字字段上，「{$field['name']}」不是");

            return null;
        }
        if ($op === 'in') {
            if (! is_array($value) || $value === [] || ! array_is_list($value) || count($value) > 50) {
                $this->error($path, 'in 的值要是 1 到 50 个值的数组');

                return null;
            }
            foreach ($value as $v) {
                if (! $this->isPlainValue($v)) {
                    $this->error($path, 'in 的每个值要是文字或数字，最长 200 个字');

                    return null;
                }
            }

            return $out + ['value' => array_values(array_map(static fn ($v) => is_string($v) ? trim($v) : $v, $value))];
        }
        if (! $this->isPlainValue($value)) {
            $this->error($path, '比较的值要是文字或数字，最长 200 个字');

            return null;
        }
        if ($kind === FieldKinds::NUMBER && ! is_numeric($value)) {
            $this->error($path, "「{$field['name']}」是数字字段，比较的值也要是数字");

            return null;
        }
        if (in_array($kind, [FieldKinds::MEMBER, FieldKinds::DEPARTMENT], true) && ! $this->isPositiveInt($value)) {
            $this->error($path, "「{$field['name']}」是成员 / 部门字段：要么写当前访问者（\$me / \$me.dept），要么写成员号 / 部门号");

            return null;
        }

        return $out + ['value' => is_string($value) ? trim($value) : $value];
    }

    /**
     * 能拿来排序、当参数的字段：存在，而且不是图片 / 附件。
     *
     * @param  array<string, array<string, string>>  $catalog
     * @return array{name: string, code: string, kind: string}|null
     */
    private function comparable(string $path, mixed $name, array $catalog, string $what): ?array
    {
        $field = is_string($name) ? ($catalog[$name] ?? null) : null;
        if ($field === null) {
            $this->error($path, '没有字段「'.$this->show($name).'」');

            return null;
        }
        if ($field['kind'] === FieldKinds::FILE) {
            $this->error($path, "「{$field['name']}」是图片 / 附件，不能用来{$what}");

            return null;
        }

        return ['name' => $field['name'], 'code' => $field['code'], 'kind' => $field['kind']];
    }

    private function isPositiveInt(mixed $v): bool
    {
        return (is_int($v) && $v > 0) || (is_string($v) && preg_match('/^[1-9][0-9]{0,15}$/', $v) === 1);
    }

    private function isPlainValue(mixed $v): bool
    {
        if (is_int($v) || is_float($v)) {
            return is_finite((float) $v);
        }

        return is_string($v) && trim($v) !== '' && mb_strlen($v) <= 200;
    }

    private function show(mixed $v): string
    {
        return is_scalar($v) ? mb_substr((string) $v, 0, 40) : '（不是文字）';
    }

    private function error(string $path, string $message): void
    {
        if (count($this->errors) < 50) {
            $this->errors[] = ['path' => $path, 'message' => $message];
        }
    }
}
