<?php

namespace App\Jdy2Counter;

use App\Jdy2Formula\FieldTree;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件：加减以外的地方要守的规矩。
 *   - 规则管着的数，页面、接口、导入、自动化、商店送来的一律不收，回一句说明；其他字段照常存；
 *   - 「数量」用的是公式的，由服务端算好再存，服务端算不了的不让存；
 *   - 分享链接、导入不能提交有启用规则的表单；
 *   - 规则在用的字段，不能从表单设计里删掉、改标识、改类型。
 * 没开（off）时一次库都不查；开着时没有规则的表单每次保存多查 2 次。
 */
final class CounterGuard
{
    /** @var array<string, array{0: string, 1: string}> 被管着的数：能用的键 => [标识, 名称] */
    private array $keys = [];

    /** @var array<string, string> 这次没收的：标识 => 名称 */
    private array $ignored = [];

    private function __construct(private readonly bool $on, private readonly string $conn, private readonly int $systemId, private readonly int $columnId) {}

    public static function of(int $companyId, string $conn, int $systemId, int $columnId): self
    {
        $me = new self(CounterBook::mode($companyId) !== 'off', $conn, $systemId, $columnId);
        foreach ($me->on ? self::controlled($conn, $systemId, $columnId) : [] as $f) {
            $me->keys[(string) $f->code] = $me->keys[(string) $f->field] = [(string) $f->code, (string) $f->label];
        }

        return $me;
    }

    /** @return list<object> */
    public static function controlled(string $conn, int $systemId, int $columnId): array
    {
        return CounterTables::orNone(static fn () => DB::connection($conn)->table(CounterTables::FIELDS)->where(['system_id' => $systemId, 'column_id' => $columnId, 'controlled' => 1])->get()->all(), []);
    }

    /** 新建：从 0 起。@param array<string, mixed> $root */
    public function create(array $root): array
    {
        foreach ($this->keys as $k => [$code, $label]) {
            if (array_key_exists($k, $root)) {
                $n = Dec::parse($root[$k]);
                ($n !== null ? ! Dec::zero($n) : ! in_array($root[$k], [null, '', []], true)) && $this->ignored[$code] = $label;
                unset($root[$k]);
            }
        }
        foreach ($this->keys as [$code]) {
            $root[$code] = 0;
        }

        return $root;
    }

    /** 修改：保持原数 @param array<string, mixed>|null $root @param array<string, mixed> $stored */
    public function update(?array $root, array $stored): ?array
    {
        foreach ($root === null ? [] : $this->keys as $k => [$code, $label]) {
            if (array_key_exists($k, $root)) {
                [$a, $b] = [Dec::parse($root[$k]), Dec::parse($stored[$code] ?? null)];
                ($a !== null && $b !== null ? Dec::cmp($a, $b) !== 0 : ($root[$k] ?? '') !== ($stored[$code] ?? '')) && $this->ignored[$code] = $label;
                unset($root[$k]);
            }
        }

        return $root;
    }

    public function owns(string $key): bool
    {
        return isset($this->keys[$key]);
    }

    public function label(string $key): string
    {
        return $this->keys[$key][1] ?? $key;
    }

    /** 返回里多带的说明 */
    public function notice(): array
    {
        return $this->ignored === [] ? [] : ['counter_ignored' => [['fields' => array_map('strval', array_keys($this->ignored)), 'message' => '「'.implode('」「', $this->ignored).'」由系统计算，没有按填的数修改']]];
    }

    // ---- 数量用的是公式 ----

    /**
     * 保存前调：规则用到的公式字段由服务端算好。没有规则、规则没用公式的，原样返回。
     *
     * @param  bool  $first  新建或草稿转提交
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     */
    public function formulas(array $schema, bool $first, string $recordId, array $storedRoot, \Closure $storedSubs, ?array $root, ?array $subs): array
    {
        $rules = $this->rules();
        if ($rules === [] || ($root === null && $subs === null && ! $first)) {
            return [$root, $subs];
        }
        $locks = $first ? array_map(static fn (object $r): int => (int) $r->version, array_filter($rules, static fn (object $r): bool => $r->status === 'enabled'))
            : (array) json_decode((string) ($this->book()->doc($this->conn, $this->systemId, $recordId)->locks ?? '[]'), true);
        $used = $locks === [] ? [] : CounterFormula::used($this->book()->load($this->conn, $locks)[0], $schema);

        return $used === [] ? [$root, $subs] : CounterFormula::settle($schema, $used, $first, $storedRoot, $storedSubs(), $root, $subs);
    }

    /** 这次保存只读一次，CounterOp 也用它 @return array<int, object> */
    public function rules(): array
    {
        return $this->rules ??= $this->on ? $this->book()->rules($this->conn, $this->systemId, $this->columnId) : [];
    }

    /** @var array<int, object>|null */
    private ?array $rules = null;

    private function book(): CounterBook
    {
        return app(CounterBook::class);
    }

    // ---- 不能提交的入口 ----

    /** 启用中的规则名；没有返回空串 */
    public static function activeRule(int $companyId, string $conn, int $systemId, int $columnId): string
    {
        if (CounterBook::mode($companyId) === 'off') {
            return '';
        }

        return (string) CounterTables::orNone(static fn () => DB::connection($conn)->table(CounterTables::RULES)->where('system_id', $systemId)->where('column_id', $columnId)
            ->whereIn('status', ['enabled', 'opening', 'broken'])->orderBy('id')->value('name'), '');
    }

    public static function importMessage(string $rule): string
    {
        return "这张表单启用了自动加减规则「{$rule}」，暂时不能导入，以免扣错数量。可以逐张填写提交；如果只是补录以前的单子，请管理员先停用规则，导入后再启用，并重新确认起点。";
    }

    // ---- 表单设计、删记录 ----

    /** 保存表单设计前调 @throws \InvalidArgumentException */
    public static function design(int $companyId, string $conn, int $systemId, int $columnId, array $schema): void
    {
        if (CounterBook::mode($companyId) === 'off') {
            return;
        }
        $db = DB::connection($conn);
        $rules = CounterTables::orNone(static fn () => $db->table(CounterTables::VERSIONS.' as v')->join(CounterTables::RULES.' as r', static fn ($j) => $j->on('r.id', '=', 'v.rule_id')->on('r.version', '=', 'v.version'))
            ->whereIn('r.status', ['enabled', 'opening', 'broken'])->get(['r.name', 'r.system_id', 'r.column_id', 'v.config'])->all(), []);
        if ($rules === []) {
            return;
        }
        $schema = (array) ($schema['fieldSchema'] ?? []);   // 传进来的是整份设计，字段清单在里面这一层
        $byId = \App\Jdy2\InstanceWritePolicy::byId($schema);
        $mine = [];
        foreach ($db->table(CounterTables::FIELDS)->where(['system_id' => $systemId, 'column_id' => $columnId])->get() as $f) {
            $mine[(int) $f->id] = $f;
        }
        $tree = null;
        foreach ($rules as $r) {
            $c = (array) json_decode((string) $r->config, true);
            $src = (int) $r->system_id === $systemId && (int) $r->column_id === $columnId;
            $need = [];   // 编号 => [标识, 名称, 在哪]
            $each = (string) ($c['each'] ?? 'root');
            if ($src) {
                $each !== 'root' && ! isset($byId[$each]) && self::inUse('明细', (string) $r->name);
                foreach ([...(array) ($c['where'] ?? []), ...array_column((array) $c['lines'], 'target'), ...array_column((array) $c['lines'], 'amount')] as $x) {
                    isset($x['id']) && $need[(string) $x['id']] = [(string) $x['code'], (string) $x['label'], ($x['in'] ?? 'root') === 'row' ? $each : ''];
                }
            }
            foreach ((array) $c['lines'] as $l) {
                if (($f = $mine[(int) $l['field_id']] ?? null) !== null) {
                    $need[(string) $f->field] = [(string) $f->code, (string) $f->label, ''];
                    foreach (($tree ??= new FieldTree($schema))->byId as $n) {
                        (string) $n->id === (string) $f->field && $n->isFormula() && self::inUse((string) $f->label, (string) $r->name, '不能改成公式');
                    }
                }
            }
            foreach ($need as $id => [$code, $label, $in]) {
                $now = $byId[$id] ?? null;
                if ($now === null) {
                    self::inUse($label, (string) $r->name);
                }
                if ((trim((string) ($now['code'] ?? '')) ?: (string) $id) !== $code) {
                    self::inUse($label, (string) $r->name, '不能改字段标识');
                }
                if (\App\Jdy2\InstanceWritePolicy::ownerSubform($now, $byId) !== $in) {
                    self::inUse($label, (string) $r->name, '不能移进或移出明细');
                }
            }
        }
    }

    private static function inUse(string $label, string $rule, string $what = '不能删除'): never
    {
        throw new \InvalidArgumentException("「{$label}」正在被自动加减规则「{$rule}」使用，{$what}。请先停用这条规则，再改表单");
    }

    /** 还有没落账的数占着的记录，先不让删 */
    public static function assertDeletable(int $companyId, string $conn, int $systemId, int $columnId, string $recordId): void
    {
        if (CounterBook::mode($companyId) === 'off') {
            return;
        }
        $held = CounterTables::orNone(static fn () => DB::connection($conn)->table(CounterTables::BALANCES.' as b')->join(CounterTables::FIELDS.' as f', 'f.id', '=', 'b.field_id')
            ->where(['f.system_id' => $systemId, 'f.column_id' => $columnId, 'b.record_id' => strtolower($recordId)])->where(static fn ($w) => $w->where('b.hold_out', '!=', 0)->orWhere('b.hold_in', '!=', 0))->exists(), false);
        if ($held) {
            throw new CounterRejected(CounterRejected::BUSY, '还有单子正在用这条记录，请稍后再删；如果一直删不掉，请管理员到自动加减的「待核对」里处理');
        }
    }

    /** 表单页面用：这几个数由系统计算，编辑时只读 @return list<string> */
    public static function fieldIds(int $companyId, int $systemId, int $columnId): array
    {
        if (CounterBook::mode($companyId) === 'off') {
            return [];
        }
        app(TenantConnectionManager::class)->configureMysql($companyId);
        try {
            return array_map(static fn (object $f): string => (string) $f->field, self::controlled(TenantConnectionManager::MYSQL_CONNECTION, $systemId, $columnId));
        } finally {
            DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        }
    }
}
