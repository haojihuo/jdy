<?php

namespace App\Support\Jdy2;

use App\Http\Middleware\Jdy2FormsGuardSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay（XJ，S08-1 / S08-2）：看板取数时「这个人能看到什么」。由 DashboardRuntimeQueryController 每个请求建一个。
 *
 * 统计范围存在看板定义 globalSettings.dataScope：
 *   viewer = 按查看人的数据权限（新建看板的缺省值）；all = 按全部数据。
 *   没有这个键的是改造前就有的看板：超管和能搭建这个系统的人按 all，其他人按 viewer（RT4-1 后改，员工看到的合计会变成自己范围内的）。
 *   all 时，没有来源表单全部数据权限、也不能搭建这个应用的人只看总合计（见 assertTotalOnly、totalOnly，RT4-7）。
 * 不管哪一种，明细、字段选项都只给这个人在来源表单里看得到的记录和字段。
 */
final class DashboardAccess
{
    public const VIEWER = 'viewer';

    public const ALL = 'all';

    /** 「按全部数据」时给没有全部数据权限的人看的数，他看不到的那部分至少要来自几个提交人（RT4-10） */
    public const MIN = 5;

    /** 不做同比环比 */
    public const NO_COMPARISON = ['mode' => 'none', 'time_field' => '', 'granularity' => 'year_month', 'display' => 'series'];

    /** @var array<string, array{can_read: bool, creators: list<int>|null}> */
    private array $forms = [];

    private ?bool $maintain = null;

    public function __construct(private readonly Request $request) {}

    /** @param  array<string, mixed>  $schema  看板有没有设置过统计范围 */
    public static function hasScope(array $schema): bool
    {
        return is_array($schema['globalSettings'] ?? null) && array_key_exists('dataScope', $schema['globalSettings']);
    }

    /** @param  array<string, mixed>  $schema */
    public static function scopeOf(array $schema): string
    {
        $settings = is_array($schema['globalSettings'] ?? null) ? $schema['globalSettings'] : [];
        if (! array_key_exists('dataScope', $settings)) {
            return self::ALL;
        }

        return $settings['dataScope'] === self::ALL ? self::ALL : self::VIEWER;
    }

    /**
     * 这次汇总按谁的范围算。草稿预览要「按全部数据」得有表单设计器的维护权限（和保存、发布同一个权限），没有就按他自己的范围。
     *
     * @param  array<string, mixed>  $schema
     */
    public function summaryScope(array $schema, string $mode, mixed $override = null, int $systemId = 0): string
    {
        $scope = self::scopeOf($schema);
        if ($mode !== 'draft') {
            // 没设置过统计范围的老看板（RT4-1 后统筹 12-16 决定）：超管和能搭建这个系统的人照旧按全部数据，其他人按自己的数据权限
            if ($scope === self::ALL && ! self::hasScope($schema) && ! $this->designer($systemId)) {
                return self::VIEWER;
            }

            return $scope;
        }
        if (in_array($override, [self::VIEWER, self::ALL], true)) {
            $scope = $override;
        } elseif (($schema['widgets'] ?? []) === [] && ! isset($schema['globalSettings'])) {
            $scope = self::VIEWER; // 还没保存过的新看板
        }

        return $scope === self::ALL && $this->canMaintain() ? self::ALL : self::VIEWER;
    }

    /**
     * 能搭建这个应用的人：有表单设计器的维护权限，且这个应用在他的搭建范围里。和保存、发布、草稿预览同一个口径（RT4-8）。
     * 看板上所有「能搭建的人不受限」的地方都用它。超管对每张表都有全部数据权限，另外按全部数据权限放行。
     */
    public function designer(int $systemId): bool
    {
        return $this->canMaintain() && Jdy2FormsGuardSupport::canDesignApp($this->request, $systemId) === true;
    }

    public function canMaintain(): bool
    {
        return $this->maintain ??= Jdy2FormsGuardSupport::hasDesignerMaintain($this->request);
    }

    /**
     * 这个人对来源表单的数据权限，和数据管理页同一个来源（company-service effective-access）。
     * 问不到就抛错，不放行。
     *
     * @return array{can_read: bool, creators: list<int>|null}  creators 为 null 表示不限
     */
    public function form(int $systemId, int $columnId): array
    {
        $key = $systemId.':'.$columnId;
        if (isset($this->forms[$key])) {
            return $this->forms[$key];
        }
        $none = ['can_read' => false, 'creators' => []];
        if ($systemId <= 0 || $columnId <= 0) {
            return $none;
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($this->request);
        try {
            $r = Http::timeout(20)->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$systemId.'/columns/'.$columnId.'/publish/effective-access');
        } catch (\Throwable) {
            throw new DashboardLimitedException('无法核对数据权限，请稍后重试', 502, 'DASHBOARD_ACCESS_UNAVAILABLE');
        }
        if (in_array($r->status(), [403, 404], true)) {
            return $this->forms[$key] = $none;
        }
        $data = $r->json();
        if (! $r->successful() || ! is_array($data)) {
            throw new DashboardLimitedException('无法核对数据权限，请稍后重试', 502, 'DASHBOARD_ACCESS_UNAVAILABLE');
        }
        if (! empty($data['is_super_admin'])) {
            return $this->forms[$key] = ['can_read' => true, 'creators' => null];
        }
        if (empty($data['can_read'])) {
            return $this->forms[$key] = $none;
        }
        if (($data['data_scope'] ?? null) === 'manage_all' && ($data['created_by_user_ids'] ?? null) === null) {
            return $this->forms[$key] = ['can_read' => true, 'creators' => null];
        }
        $ids = is_array($data['created_by_user_ids'] ?? null) ? $data['created_by_user_ids'] : [];

        return $this->forms[$key] = [
            'can_read' => true,
            'creators' => array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0))),
        ];
    }

    /**
     * 数据流的结果不记录每一行是谁的，所以只能整张给或整张不给：
     * 这个人对它用到的每一张表单都有全部数据权限才给；完全不来自表单的（外部数据库、导入文件）按看板的查看权限。
     *
     * @param  mixed  $sources  datafactory-service 给的来源表单 [{system_id, column_id}]；不是数组说明那边还没更新，不放行
     */
    public function flowIsOpen(mixed $sources): bool
    {
        if (! is_array($sources)) {
            return false;
        }
        foreach ($sources as $source) {
            $access = $this->form((int) ($source['system_id'] ?? 0), (int) ($source['column_id'] ?? 0));
            if (! $access['can_read'] || $access['creators'] !== null) {
                return false;
            }
        }

        return true;
    }

    public static function formDenied(): DashboardLimitedException
    {
        return new DashboardLimitedException('你没有查看来源表单数据的权限，这里不显示', 403, 'DASHBOARD_SOURCE_DENIED');
    }

    public static function flowDenied(): DashboardLimitedException
    {
        return new DashboardLimitedException('数据流的结果不区分每条是谁的。你没有来源表单的全部数据权限，这里不显示', 403, 'DASHBOARD_SOURCE_DENIED');
    }

    /**
     * 来源表单里这个人看不到的字段（设计器里设成隐藏、员工页面上也用不着的），和员工读表单定义时去掉的是同一批。
     * 能搭建这个应用的人不受限。定义号对应的内容不会变，缓存一天。
     *
     * @return array<string, true>  字段编码；子表字段是「子表编码.字段编码」
     */
    public function hiddenFields(int $systemId, int $definitionId): array
    {
        $key = 'jdy2:dash-hidden:'.Jdy2FormsGuardSupport::context($this->request)[0].':'.$systemId.':'.$definitionId;
        $hidden = null;
        try {
            $hidden = Cache::get($key);
        } catch (\Throwable) {
            // 缓存不可用就直接问
        }
        if (! is_array($hidden)) {
            $hidden = $this->readHiddenFields($systemId, $definitionId);
            try {
                Cache::put($key, $hidden, 86400);
            } catch (\Throwable) {
            }
        }
        if ($hidden === []) {
            return [];
        }
        return $this->designer($systemId) ? [] : $hidden;
    }

    /** @return array<string, true> */
    private function readHiddenFields(int $systemId, int $definitionId): array
    {
        $fail = static fn () => throw new DashboardLimitedException('无法核对字段权限，请稍后重试', 502, 'DASHBOARD_ACCESS_UNAVAILABLE');
        try {
            $r = Http::timeout(30)->acceptJson()
                ->withHeaders(Jdy2FormsGuardSupport::formsHeaders($this->request, $systemId))
                ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/designer/definitions', ['definition_id' => $definitionId]);
        } catch (\Throwable) {
            $fail();
        }
        if (! $r->successful()) {
            $fail();
        }
        $fields = $r->json('schema.fieldSchema');
        if (! is_array($fields)) {
            $fail();
        }
        $ids = static fn (array $list): array => array_filter(array_column(array_filter($list, 'is_array'), 'id'), 'is_string');
        $gone = array_flip(array_diff($ids($fields), $ids(RuntimeDefinitionFields::forEmployee($fields))));
        if ($gone === []) {
            return [];
        }
        $byId = [];
        foreach ($fields as $f) {
            if (is_array($f) && is_string($f['id'] ?? null)) {
                $byId[$f['id']] = $f;
            }
        }
        $code = static function (array $f): string {
            foreach (['code', 'name', 'id'] as $k) {
                if (trim((string) ($f[$k] ?? '')) !== '') {
                    return trim((string) $f[$k]);
                }
            }

            return '';
        };
        $out = [];
        foreach (array_keys($gone) as $id) {
            $f = $byId[$id];
            $prefix = '';
            for ($p = (string) ($f['parentId'] ?? ''), $i = 0; $p !== '' && isset($byId[$p]) && $i < 32; $p = (string) ($byId[$p]['parentId'] ?? ''), $i++) {
                if (($byId[$p]['type'] ?? '') === 'subform') {
                    $prefix = $code($byId[$p]).'.';
                    break;
                }
            }
            $out[$prefix.$code($f)] = true;
        }

        return $out;
    }

    /**
     * 明细行只留显示的列：筛选、排序用到的字段不跟着出来。
     *
     * @param  list<mixed>  $items
     * @param  list<array<string, mixed>>  $columns
     * @return list<array<string, mixed>>
     */
    public static function project(array $items, array $columns): array
    {
        $root = [];
        $children = [];
        foreach ($columns as $column) {
            $id = (string) ($column['fieldId'] ?? '');
            if (($column['fieldType'] ?? '') === 'subform' && is_array($column['children'] ?? null)) {
                $children[$id] = array_flip(array_map(static fn ($c): string => (string) ($c['fieldId'] ?? ''), $column['children']));
            } elseif ($id !== '') {
                $root[$id] = true;
            }
        }
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $row = array_intersect_key($item, $root);
            if (array_key_exists('__subforms', $item)) {
                $row['__subforms'] = [];
                foreach ($children as $id => $keys) {
                    $lines = is_array($item['__subforms'][$id] ?? null) ? $item['__subforms'][$id] : [];
                    $row['__subforms'][$id] = array_map(static fn ($l): array => is_array($l) ? array_intersect_key($l, $keys) : [], array_values($lines));
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * 「按全部数据」的看板上，查看人没有来源表单全部数据权限、也不能搭建这个应用时，只给不带任何条件的总合计
     * （XJ，RT4-7，统筹 12-16 决定）：不能筛选、不分组、不做同比环比；带固定条件的图表、数据流来源的图表、最大最小值不给。
     * 这样不管多少个看板、改过多少版，这些人拿到的都是「这张表全部记录」的合计，没有两个不同范围的数可以相减。
     */
    public function unrestricted(int $systemId): bool
    {
        return $this->designer($systemId);
    }

    private const LOCKED = '这个看板按全部数据统计。你没有来源表单全部数据的查看权限，';

    public static function noFilter(): DashboardLimitedException
    {
        return new DashboardLimitedException(self::LOCKED.'不能再按条件筛选，只能看设计人发布的总合计', 422, 'DASHBOARD_FILTER_LOCKED');
    }

    /**
     * 图表本身能不能只给总合计。不能的直接说原因。
     *
     * @param  list<array<string, mixed>>  $metrics
     * @param  array{filters?: list<mixed>}  $filterGroup  图表自己的固定条件
     * @param  array<string, true>  $hidden  对他隐藏的字段
     */
    public static function assertTotalOnly(array $metrics, array $filterGroup, bool $flow = false, array $hidden = []): void
    {
        if ($flow) {
            // 数据流里可能筛掉了一部分记录、或者联查丢了记录，它的合计和表单的合计一减就是那部分记录的数
            throw new DashboardLimitedException(self::LOCKED.'数据流的结果可能只取了部分记录，这里不显示', 403, 'DASHBOARD_TOTAL_ONLY');
        }
        foreach ($metrics as $m) {
            if (isset($hidden[(string) ($m['fieldId'] ?? '')])) {
                // 隐藏字段（身份证号这类）做成的求和、计数卡：数本身就是在拼隐藏字段的内容
                throw new DashboardLimitedException(self::LOCKED.'这个图表用的字段对你是隐藏的，这里不显示', 403, 'DASHBOARD_TOTAL_ONLY');
            }
        }
        if (($filterGroup['filters'] ?? []) !== []) {
            // 两个图表的固定条件不同（「部门=A」「部门=B」），用全部的合计一减就是剩下那几条的数
            throw new DashboardLimitedException(self::LOCKED.'这个图表带固定条件，这里不显示', 403, 'DASHBOARD_TOTAL_ONLY');
        }
        foreach ($metrics as $m) {
            if (in_array($m['aggregation'] ?? '', ['min', 'max'], true)) {
                throw new DashboardLimitedException(self::LOCKED.'最大值、最小值就是某一条记录的数，这里不显示', 403, 'DASHBOARD_TOTAL_ONLY');
            }
        }
    }

    /**
     * @param  list<int>  $people  每个指标字段，他看不到的有值记录来自几个提交人
     */
    public static function assertEnoughPeople(array $people): void
    {
        foreach ($people as $n) {
            if ($n > 0 && $n < self::MIN) {
                throw new DashboardLimitedException('这个图表统计的数据来自不到 '.self::MIN.' 个人，为避免看出个别人的数据，这里不显示');
            }
        }
    }

    /**
     * 只留总合计。门槛按「查看人看不到的记录来自多少个不同的提交人」算（RT4-10，统筹 12-17 决定）：每个指标字段，
     * 他看不到、这个字段有值的记录，要么一条没有，要么来自不少于 5 个提交人。提交人以创建人为准，没有创建人的记录合起来算一个。
     * 按条数算（RT4-9）挡不住两个人配合：一个人交 4 条凑过门槛，另一个看不到这张表的人拿到合计，两人一减就是老板那一条；
     * 按人数算时，这两个人看到的都是「老板加交数的那个人」两个提交人，都不给。
     *
     * @param  array<string, mixed>  $result  不分组、不比较取回来的结果
     * @param  list<int>  $people  每个指标字段，他看不到的有值记录来自几个提交人
     * @return array<string, mixed>
     */
    public static function totalOnly(array $result, array $people): array
    {
        self::assertEnoughPeople($people);
        $series = [];
        foreach (is_array($result['series'] ?? null) ? $result['series'] : [] as $s) {
            $values = array_values(is_array($s['values'] ?? null) ? $s['values'] : []);
            $s['values'] = [$values[0] ?? ($result['totals'][$s['fieldId'] ?? ''] ?? null)];
            $series[] = $s;
        }
        $result['categories'] = ['合计'];
        $result['series'] = $series;
        $result['periods'] = [];
        $result['comparison'] = self::NO_COMPARISON;
        $result['notice'] = self::LOCKED.'这里只显示总合计，不分组，也不能筛选';

        return $result;
    }

    /**
     * 图表真正显示的字段（维度、指标、进度图的当前值和目标值），不含只用来过滤的。
     *
     * @param  array<string, mixed>  $widget
     * @return list<string>
     */
    public static function shownFieldIds(array $widget): array
    {
        $ids = [];
        foreach (['dimensions', 'metrics', 'currentValueField', 'targetValueField'] as $key) {
            foreach ((array) ($widget['dataBinding'][$key] ?? []) as $item) {
                $id = is_array($item) && is_string($item['fieldId'] ?? null) ? trim($item['fieldId']) : '';
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }
        }

        return array_map('strval', array_keys($ids));
    }

    /**
     * 字段名单只留绑定过的（含子表的子字段）。
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public static function keepFields(array $fields, array $ids): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (is_array($field['children'] ?? null)) {
                $field['children'] = array_values(array_filter($field['children'], static fn ($c): bool => in_array(($field['fieldId'] ?? '').'.'.($c['fieldId'] ?? ''), $ids, true)));
                if ($field['children'] !== []) {
                    $out[] = $field;
                }
            } elseif (in_array($field['fieldId'] ?? '', $ids, true)) {
                $out[] = $field;
            }
        }

        return $out;
    }

    /**
     * 去掉这个人看不到的列；子表的列按「子表编码.字段编码」判断，子列都没了整个子表也去掉。
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, true>  $hidden
     * @return list<array<string, mixed>>
     */
    public static function visibleColumns(array $columns, array $hidden): array
    {
        $out = [];
        foreach ($columns as $column) {
            $id = (string) ($column['fieldId'] ?? '');
            if (isset($hidden[$id])) {
                continue;
            }
            if (($column['fieldType'] ?? '') === 'subform' && is_array($column['children'] ?? null)) {
                $column['children'] = array_values(array_filter($column['children'], static fn ($c): bool => ! isset($hidden[$id.'.'.($c['fieldId'] ?? '')])));
                if ($column['children'] === []) {
                    continue;
                }
            }
            $out[] = $column;
        }

        return $out;
    }

    public static function refuse(DashboardLimitedException $e): JsonResponse
    {
        if ($e->status >= 500) {
            Log::warning('jdy2.dashboard_access.unavailable', ['message' => $e->getMessage()]);
        }

        return response()->json(['code' => $e->reason, 'message' => $e->getMessage()], $e->status);
    }
}
