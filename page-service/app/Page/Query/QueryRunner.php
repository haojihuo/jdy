<?php

namespace App\Page\Query;

use App\Models\PageVersion;
use App\Page\Access\DataScope;
use App\Page\Access\TotalGuard;
use App\Page\Manifest\FieldKinds;
use App\Page\Platform\CompanyClient;
use App\Page\Platform\DataFactoryClient;
use App\Page\Platform\FormsClient;
use App\Page\Platform\PlatformUnavailable;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Cache;

/**
 * 按清单取数。页面只说「要哪个数据源、带哪几个参数」，别的都由这里按存下来的清单（resolved）定：
 *   - 读哪张表单 / 哪个数据流、回哪些字段：清单里写死的，页面改不了；
 *   - 固定条件、当前访问者条件：每次都加，页面传什么都去不掉；
 *   - 页面能传的只有清单 params 里登记的参数，加上翻页（page / page_size）和排序（sort / order，只能按登记过的字段）；
 *     没登记的参数直接拒绝，不是悄悄忽略——写页面的人（以后是 AI）要能马上知道写错了。
 * 调用前必须已经过了 AccessGate（这个人能打开这个栏目）。能打开页面不等于能看表单里的全部数据：
 * 记录和字段按查看人在来源表单里的权限给，总条数按清单的 data_scope（见 DataScope）。
 * 企业号不经过这里：两个 client 只从 CompanyContext 取。
 */
class QueryRunner
{
    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly DataFactoryClient $flows,
        private readonly CompanyContext $context,
        private readonly DataScope $scope,
    ) {}

    /**
     * @param  array<string, mixed>  $params  页面传来的
     * @param  array{user_id: int, member_id: int, name: string, dept_id: int, dept_name: string}  $viewer
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, has_more: bool, updated_at: string|null, limited?: bool, notice?: string}
     */
    public function run(PageVersion $version, string $sourceKey, array $params, array $viewer): array
    {
        $source = null;
        foreach (($version->resolved['sources'] ?? []) as $s) {
            if (is_array($s) && ($s['key'] ?? null) === $sourceKey) {
                $source = $s;
                break;
            }
        }
        if ($source === null) {
            throw new QueryRejected("数据清单里没有名叫 {$sourceKey} 的数据源");
        }

        $ask = $this->parseParams($source, $params);

        // 当前访问者条件：认不出访问者是谁（不是本企业的成员、姓名是空的）就一条都不给，不是不加条件
        $me = [];
        foreach ($source['where'] as $cond) {
            if (! isset($cond['me'])) {
                continue;
            }
            $value = match ($cond['me']) {
                'member' => $viewer['member_id'] > 0 ? (string) $viewer['member_id'] : '',
                'dept' => $viewer['dept_id'] > 0 ? (string) $viewer['dept_id'] : '',
                'name' => trim($viewer['name']),
                'dept_name' => trim($viewer['dept_name']),
                default => '',
            };
            if ($value === '') {
                // 「不等于我」在认不出我的时候同样不给：宁可少给
                return $this->emptyResult($ask);
            }
            $me[$cond['me']] = $value;
        }

        [$ask, $see] = $this->see($version, $source, $ask, $viewer['user_id']);
        $load = fn (): array => $this->load($version, $source, $ask, $me, $see);
        $ttl = (int) config('page.query_cache_seconds');
        if ($ttl <= 0) {
            return $load();
        }
        // 能看的范围一样的人才共用一份：带当前访问者条件的、数据权限受限的都按人分开记
        $mine = $me !== [] || $see['headers'] !== [] || ! $see['rows'];
        $cacheKey = 'page:q2:'.sha1(json_encode([
            $this->context->id(), $version->id, $sourceKey, $ask, $see, $mine ? $viewer['user_id'] : null,
        ], JSON_UNESCAPED_UNICODE));

        return Cache::remember($cacheKey, $ttl, $load);
    }

    /**
     * 这个人在这个数据源里能看到什么：能不能看到记录、带什么权限头、哪些字段不给、总条数是不是另按全部数据算。
     * 一条一条的记录永远按查看人；页面传的参数不能用到他看不到的字段上（否则靠「筛得到、筛不到」就能试出值）。
     *
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $ask
     * @return array{0: array<string, mixed>, 1: array{rows: bool, headers: array<string, string>, hidden: list<string>, whole_total: bool}}
     */
    private function see(PageVersion $version, array $source, array $ask, int $userId): array
    {
        // 页面翻页时 total 要和翻得到的条数对得上，给查看人自己的；不翻页（拿来当统计数字）才按全部数据
        $whole = DataScope::of($version->resolved) === DataScope::ALL && ! $ask['paged'];
        $hidden = [];
        $headers = [];
        if ($source['kind'] === 'form') {
            [$sys, $col] = [(int) $source['system_id'], (int) $source['column_id']];
            $access = $this->scope->form($userId, $sys, $col);
            $rows = $access['can_read'];
            $full = $rows && $access['creators'] === null;
            $headers = $access['headers'];
            $hidden = $this->scope->hiddenFields($userId, $sys, $col, $this->currentDefinition($source, (int) $version->created_by));
        } else {
            $info = $this->flows->fields((int) $source['system_id'], (int) $source['flow_id']);
            if ($info === null) {
                throw new PlatformUnavailable('数据流现在没有可用的结果（没发布、还没跑过，或者字段变了）', 'stale');
            }
            $rows = $full = $this->scope->flowIsOpen($userId, $info['source_forms']);
            if (! $rows && DataScope::of($version->resolved) === DataScope::ALL && $info['all_grouped']) {
                // 整张结果都是汇总过的：它就是设计人要公开的统计数。没列出来的字段当看不到处理，不能拿去筛
                $rows = $full = true;
                $shown = array_column($source['fields'], 'code');
                foreach ($info['fields'] as $f) {
                    if (! in_array($f['code'], $shown, true)) {
                        $hidden[$f['code']] = true;
                    }
                }
            }
        }
        $whole = $whole && ! $full;
        if (! $rows && ! $whole) {
            throw new QueryDenied($source['kind'] === 'form'
                ? "你没有查看「{$source['label']}」数据的权限，这里不显示"
                : "「{$source['label']}」的结果不区分每条是谁的，你没有来源表单的全部数据权限，这里不显示");
        }

        foreach ($ask['filters'] as $i => $f) {
            $left = array_values(array_filter($f['fields'], static fn (array $field): bool => ! isset($hidden[$field['code']])));
            if ($left === []) {
                throw new QueryRejected('你没有查看这个字段的权限，不能按它筛选');
            }
            $ask['filters'][$i]['fields'] = $left;
        }
        if ($ask['sorted'] && isset($hidden[$ask['sort']['code']])) {
            throw new QueryRejected('你没有查看这个字段的权限，不能按它排序');
        }

        return [$ask, ['rows' => $rows, 'headers' => $headers, 'hidden' => array_map('strval', array_keys($hidden)), 'whole_total' => $whole]];
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $ask
     * @param  array<string, string>  $me
     * @param  array{rows: bool, headers: array<string, string>, hidden: list<string>, whole_total: bool}  $see
     */
    private function load(PageVersion $version, array $source, array $ask, array $me, array $see): array
    {
        $read = fn (array $ask, array $headers): array => $source['kind'] === 'form'
            ? $this->runForm($source, $ask, $me, $version, $headers)
            : $this->runFlow($source, $ask, $me);
        $result = $see['rows'] ? $read($ask, $see['headers']) : $this->emptyResult($ask);
        if ($see['hidden'] !== []) {
            $gone = [];
            foreach ($source['fields'] as $field) {
                if (in_array($field['code'], $see['hidden'], true)) {
                    $gone[$field['name']] = null;
                }
            }
            $result['items'] = array_map(static fn (array $item): array => array_replace($item, $gone), $result['items']);
        }
        if (! $see['whole_total']) {
            return $result;
        }

        // 全部数据有几条，和谁在看无关：记两分钟，筛一次要数好几遍，大表上不记会很慢
        $count = function (array $filters) use ($version, $source, $me, $read): int {
            $key = 'page:n:'.sha1(json_encode([$this->context->id(), $version->id, $source['key'], $filters, $me], JSON_UNESCAPED_UNICODE));

            return (int) Cache::remember($key, $filters === [] ? max(1, (int) config('page.query_cache_seconds')) : 120,
                fn (): int => $read(['filters' => $filters, 'sort' => null, 'page' => 1, 'page_size' => 1], [])['total']);
        };
        $total = TotalGuard::total($ask['filters'], $count);
        if ($total !== null) {
            return ['total' => $total] + $result;
        }

        return $result + ['limited' => true, 'notice' => '这个页面按全部数据统计；加了筛选条件后，为避免看出别人的数据，总条数只算你能看到的'];
    }

    /**
     * 页面传来的参数 → 这次查询要加的东西。只认登记过的。
     *
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $params
     * @return array{filters: list<array{op: string, fields: list<array<string, string>>, value: string}>, sort: array{code: string, kind: string, dir: string}|null, page: int, page_size: int, paged: bool, sorted: bool}
     */
    private function parseParams(array $source, array $params): array
    {
        $declared = $source['params'] ?? [];
        $sortable = [];
        foreach (($source['sortable'] ?? []) as $f) {
            $sortable[$f['name']] = $f;
        }
        $maxLen = (int) config('page.max_param_length');
        $filters = [];
        $sortName = null;
        $order = null;
        $page = 1;
        $pageSize = (int) $source['page_size'];

        foreach ($params as $name => $value) {
            $name = (string) $name;
            if ($value === null || $value === '') {
                continue;   // 没填的筛选项：不加条件
            }
            if ($name === 'page' || $name === 'page_size') {
                if (! (is_int($value) || (is_string($value) && preg_match('/^[0-9]{1,6}$/', $value) === 1)) || (int) $value < 1) {
                    throw new QueryRejected("{$name} 要是正整数");
                }
                if ($name === 'page') {
                    $page = min((int) $value, (int) config('page.max_page'));
                } else {
                    // 每页条数有上限：超了按上限给，不报错
                    $pageSize = min((int) $value, (int) config('page.max_page_size'));
                }

                continue;
            }
            if ($name === 'sort') {
                if (! is_string($value)) {
                    throw new QueryRejected('sort 要是字段名');
                }
                $sortName = $value;

                continue;
            }
            if ($name === 'order') {
                if (! in_array($value, ['asc', 'desc'], true)) {
                    throw new QueryRejected('order 只能是 asc 或 desc');
                }
                $order = $value;

                continue;
            }
            if (! isset($declared[$name])) {
                throw new QueryRejected("数据源 {$source['key']} 没有登记参数 {$name}（要在数据清单的 params 里写上才能传）");
            }
            if (is_bool($value) || ! is_scalar($value)) {
                throw new QueryRejected("参数 {$name} 的值要是文字或数字");
            }
            $text = trim((string) $value);
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > $maxLen) {
                throw new QueryRejected("参数 {$name} 太长了，最多 {$maxLen} 个字");
            }
            $filters[] = ['op' => $declared[$name]['op'], 'fields' => $declared[$name]['fields'], 'value' => $text];
        }

        $sort = $source['sort'] ?? null;
        if ($sortName !== null) {
            // "-price" = 按 price 从大到小
            if (str_starts_with($sortName, '-')) {
                $sortName = substr($sortName, 1);
                $order ??= 'desc';
            }
            if (! isset($sortable[$sortName])) {
                throw new QueryRejected("数据源 {$source['key']} 不能按 {$sortName} 排序（要在数据清单 params 的 sort 里写上）");
            }
            $sort = $sortable[$sortName] + ['dir' => $order ?? 'asc'];
        } elseif ($order !== null && $sort !== null) {
            $sort['dir'] = $order;
        }

        return [
            'filters' => $filters,
            'sort' => $sort === null ? null : ['code' => $sort['code'], 'kind' => $sort['kind'], 'dir' => $sort['dir']],
            'page' => $page,
            'page_size' => $pageSize,
            'paged' => ($params['page'] ?? null) !== null && $params['page'] !== '',
            'sorted' => $sortName !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $ask
     * @param  array<string, string>  $me
     * @param  array<string, string>  $access  查看人的权限头；空的 = 整个栏目
     */
    private function runForm(array $source, array $ask, array $me, PageVersion $version, array $access): array
    {
        $types = [];
        $filters = [];
        foreach ($source['where'] as $cond) {
            $types[$cond['code']] = FieldKinds::formServerType($cond['kind']);
            $filters[] = [
                'fieldId' => $cond['code'],
                'operator' => $cond['op'] === 'like' ? 'contains' : $cond['op'],
                'value' => isset($cond['me']) ? [$me[$cond['me']]] : ($cond['value'] ?? null),
            ];
        }
        $body = [];
        foreach ($ask['filters'] as $f) {
            if (count($f['fields']) > 1) {
                // 在几个字段里搜：表单服务的关键词搜索（各字段之间是「或」，和别的条件之间是「且」）
                $body['keyword'] = $f['value'];
                $body['keyword_field_ids'] = array_column($f['fields'], 'code');

                continue;
            }
            $field = $f['fields'][0];
            $types[$field['code']] = FieldKinds::formServerType($field['kind']);
            $filters[] = ['fieldId' => $field['code'], 'operator' => $f['op'] === 'like' ? 'contains' : 'eq', 'value' => [$f['value']]];
        }
        if ($ask['sort'] !== null) {
            $types[$ask['sort']['code']] = FieldKinds::formServerType($ask['sort']['kind']);
            $body['sort_field'] = $ask['sort']['code'];
            $body['sort_order'] = $ask['sort']['dir'];
        }

        $result = $this->forms->query((int) $source['system_id'], $body + [
            // 权限是按哪个栏目算的，表单服务会核对
            'system_id' => (int) $source['system_id'],
            'column_id' => (int) $source['column_id'],
            'definition_id' => $this->currentDefinition($source, (int) $version->created_by),
            'field_ids' => array_column($source['fields'], 'code'),
            // 只给已提交的：草稿不算数据
            'status' => 'submitted',
            'filter_match_mode' => 'all',
            'filters' => $filters,
            'field_types' => (object) $types,
            'page' => $ask['page'],
            'per_page' => $ask['page_size'],
        ], $access);

        $items = [];
        foreach ($result['items'] as $row) {
            $root = is_array($row['root_values'] ?? null) ? $row['root_values'] : [];
            $item = [
                '_id' => (string) ($row['mongo_instance_id'] ?? ''),
                '_created_at' => $row['created_at'] ?? null,
                '_updated_at' => $row['updated_at'] ?? null,
            ];
            // 只回清单里写了的字段，哪怕表单服务多给了
            foreach ($source['fields'] as $field) {
                $item[$field['name']] = $root[$field['code']] ?? null;
            }
            $items[] = $item;
        }

        return $this->result($items, $result['total'], $ask, null);
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $ask
     * @param  array<string, string>  $me
     */
    private function runFlow(array $source, array $ask, array $me): array
    {
        $ops = ['eq' => 'eq', 'ne' => 'neq', 'in' => 'in', 'like' => 'contains', 'gt' => 'gt', 'gte' => 'gte', 'lt' => 'lt', 'lte' => 'lte', 'empty' => 'is_empty', 'not_empty' => 'is_not_empty'];
        $filters = [];
        foreach ($source['where'] as $cond) {
            $filter = ['field_code' => $cond['code'], 'operator' => $ops[$cond['op']]];
            if (! in_array($cond['op'], ['empty', 'not_empty'], true)) {
                $filter['value'] = isset($cond['me']) ? $me[$cond['me']] : $cond['value'];
            }
            $filters[] = $filter;
        }
        $body = [];
        foreach ($ask['filters'] as $f) {
            if (count($f['fields']) > 1) {
                $group = [];
                foreach ($f['fields'] as $field) {
                    $group[] = ['field_code' => $field['code'], 'operator' => 'contains', 'value' => $f['value']];
                }
                $body['filter_group'] = ['match_mode' => 'any', 'filters' => $group];

                continue;
            }
            $filters[] = ['field_code' => $f['fields'][0]['code'], 'operator' => $f['op'] === 'like' ? 'contains' : 'eq', 'value' => $f['value']];
        }
        if ($ask['sort'] !== null) {
            $body['sort_field'] = $ask['sort']['code'];
            $body['sort_order'] = $ask['sort']['dir'];
        }

        $result = $this->flows->rows((int) $source['system_id'], (int) $source['flow_id'], $body + [
            'field_codes' => array_column($source['fields'], 'code'),
            'filters' => $filters,
            'page' => $ask['page'],
            'per_page' => $ask['page_size'],
        ]);

        $items = [];
        foreach ($result['items'] as $row) {
            $item = [];
            foreach ($source['fields'] as $field) {
                $item[$field['name']] = $row[$field['code']] ?? null;
            }
            $items[] = $item;
        }

        return $this->result($items, $result['total'], $ask, $result['updated_at']);
    }

    /**
     * 表单现在发布的是哪一版定义。表单每重新发布一次定义号就换一个；查记录是按栏目查的，新旧定义下建的记录都在，
     * 但要给一个现在还在的定义号。用存这一版页面的人的身份问（他有设计权限），问不到就用存清单时的那个。
     *
     * @param  array<string, mixed>  $source
     */
    private function currentDefinition(array $source, int $savedBy): int
    {
        $sys = (int) $source['system_id'];
        $col = (int) $source['column_id'];
        $key = 'page:def:'.$this->context->id().":{$sys}:{$col}";
        $cached = Cache::get($key);
        if (is_int($cached) && $cached > 0) {
            return $cached;
        }
        $now = $this->company->publishedDefinitionId($savedBy, $sys, $col) ?? (int) $source['definition_id'];
        Cache::put($key, $now, (int) config('page.platform_cache_ttl'));

        return $now;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $ask
     */
    private function result(array $items, int $total, array $ask, ?string $updatedAt): array
    {
        return [
            'items' => $items,
            'total' => $total,
            'page' => $ask['page'],
            'page_size' => $ask['page_size'],
            'has_more' => $ask['page'] * $ask['page_size'] < $total,
            'updated_at' => $updatedAt,
        ];
    }

    /** @param  array<string, mixed>  $ask */
    private function emptyResult(array $ask): array
    {
        return $this->result([], 0, $ask, null);
    }
}
