<?php

namespace App\Jdy2Counter;

use App\Jdy2Automation\RecordEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件：一次保存里的加减。表单服务在保存的几个点上调它；没有规则的表单拿到的是空操作，什么都不做。
 *
 * 新建：单子先写好（索引行还是 writing，谁也看不见）→ create() 在一个事务里扣数、写流水、把索引行转正。不够就整个回滚，单子由原来的补偿删掉。
 * 修改、删除：hold() 先占住 → 写正文时带上 marks() / where() → settle() 落账并更新索引行。正文没写成就 cancel()。
 * 正文上的 jdy2_counter_op 记着「最后一次写它的是哪次操作」，恢复时凭它知道正文到底写没写进去，不用猜。
 */
final class CounterOp
{
    private array $want = [];

    private array $rules = [];

    private array $fields = [];

    private array $rows = [];

    private array $show = [];

    private array $locks = [];

    private array $holds = [];

    private array $over = [];

    /** 超了的是哪几个数 */
    private array $overFields = [];

    private bool $held = false;

    public readonly string $id;

    private function __construct(
        private readonly ?CounterBook $book, private readonly int $companyId = 0, private readonly string $conn = '', private readonly int $systemId = 0,
        private readonly int $columnId = 0, private string $recordId = '', private readonly int $actorId = 0, private readonly string $reason = '', private readonly string $seenOp = '', private readonly string $seenBooked = '',
    ) {
        $this->id = $book === null ? '' : bin2hex(random_bytes(12));
    }

    public static function none(): self
    {
        return new self(null);
    }

    /**
     * 新建单子。在写正文之前调：数量填错、选错记录、暂停中，直接拦下，什么都不写。
     *
     * @param  array<string, mixed>  $root
     * @param  array<string, mixed>  $subs
     */
    public static function forCreate(int $companyId, string $conn, int $systemId, int $columnId, int $actorId, string $status, array $root, array $subs, ?array $rules = null): self
    {
        $mode = CounterBook::mode($companyId);
        if ($mode === 'off' || $status !== 'submitted') {
            return self::none();
        }
        $book = app(CounterBook::class);
        $rules ??= $book->rules($conn, $systemId, $columnId);
        $locks = self::live($rules, $mode);
        if ($locks === []) {
            return self::none();
        }
        if (app()->bound('request') && request()->headers->get('X-Jdy2-Submit-Source') === 'share') {
            throw new CounterRejected(CounterRejected::SHARE, '这张表单设置了自动加减，不能从分享链接提交，请登录后填写');
        }
        $op = new self($book, $companyId, $conn, $systemId, $columnId, '', $actorId, 'submit');
        $op->locks = $locks;
        $op->plan($root, $subs, []);

        return $op;
    }

    /**
     * 改单子、删单子。$after 是存完以后的样子（状态、主表、全部明细）；$subs 传闭包，没有规则时不会去读明细。
     *
     * @param  array<string, mixed>  $main  保存开始时读到的正文
     * @param  array<string, mixed>  $root
     */
    public static function forChange(int $companyId, string $conn, array $main, string $recordId, int $actorId, string $after, array $root, \Closure $subs, string $reason = 'edit', ?array $rules = null): self
    {
        $mode = CounterBook::mode($companyId);
        if ($mode === 'off') {
            return self::none();
        }
        $systemId = (int) ($main['system_id'] ?? 0);
        $columnId = (int) ($main['column_id'] ?? 0);
        $book = app(CounterBook::class);
        $rules ??= $book->rules($conn, $systemId, $columnId);
        if ($rules === []) {
            return self::none();
        }
        $doc = $book->doc($conn, $systemId, $recordId);
        if ($doc !== null && $doc->state === 'pending' && (int) $doc->since_ts < time() - (int) config('jdy2_counter.inline_recover_seconds', 60)) {
            app(CounterRecovery::class)->one($companyId, $conn, $doc);   // 上一次保存中途断了：先收尾
            throw CounterRejected::busy();                              // 收尾可能改了内容，让他重新打开再存
        }
        $before = (string) ($main['status'] ?? '');
        $first = $after === 'submitted' && $before !== 'submitted' && $before !== 'deleted';
        // 首次提交：锁定现在启用的规则和版本；以后改、删、恢复都照这一版。启用规则以前就提交的单子没有这一行，永远不计
        $locks = $first ? self::live($rules, $mode) : (array) json_decode((string) ($doc->locks ?? '[]'), true);
        if ($doc === null && $locks === []) {
            return self::none();
        }
        if ($mode === 'pause') {
            throw self::paused();
        }
        $op = new self($book, $companyId, $conn, $systemId, $columnId, strtolower($recordId), $actorId, $first ? 'submit' : $reason, (string) ($main['jdy2_counter_op'] ?? ''), (string) ($doc->last_op ?? ''));
        $op->locks = $locks;
        $counted = $doc === null ? [] : $book->counted($conn, (int) $doc->id);
        $after === 'submitted' ? $op->plan($root, $subs(), $counted) : $op->fieldsOf($counted);

        return $op;
    }

    /** 要走审批的单子还不支持加减：提交了却不扣，比不让提交更糟 */
    public function assertNoApproval(bool $approval): void
    {
        if ($approval && $this->active()) {
            throw new CounterRejected(CounterRejected::PAUSED, '这张表单需要审批，暂不支持自动加减，不能提交。请管理员先停用自动加减规则');
        }
    }

    /** 单独改一行明细时，用到这一行的公式（合计）不会跟着重算：数量是公式的，要打开整张单改 */
    public function assertNoFormula(\Closure $schema): void
    {
        if ($this->rules !== [] && CounterFormula::used($this->rules, $schema()) !== []) {
            throw new CounterRejected(CounterRejected::INVALID_AMOUNT, '这张表单的加减数量是公式算出来的，不能单独改一行明细，请打开整张单修改');
        }
    }

    public function active(): bool
    {
        return $this->book !== null;
    }

    /** 写正文时一起写上的记号 */
    public function marks(): array
    {
        return $this->active() ? ['jdy2_counter_op' => $this->id] : [];
    }

    /** 写正文时多带的条件：恢复任务已经判定这次操作作废的，正文就写不进去了 */
    public function where(): array
    {
        return $this->active() ? ['jdy2_counter_void' => ['$ne' => $this->id]] : [];
    }

    /** 新建：扣数和索引行转正在同一个事务里 */
    public function create(string $recordId, \Closure $write): void
    {
        if (! $this->active()) {
            $write();

            return;
        }
        $this->recordId = strtolower($recordId);
        // 改本单自己的数：算的时候单子还没有编号，键的最后一段是空的，这里补上
        foreach (['want', 'rows'] as $p) {
            $fixed = [];
            foreach ($this->{$p} as $k => $v) {
                $fixed[str_ends_with((string) $k, ':') ? $k.$this->recordId : $k] = $v;
            }
            $this->{$p} = $fixed;
        }
        $this->events();
        $ids = $this->book->balanceIds($this->conn, self::keys($this->want));
        $db = DB::connection($this->conn);
        try {
            $changed = $this->createIn($db, $ids, $write);
        } catch (CounterRejected $e) {
            throw $e;
        } catch (\Throwable $e) {
            // 提交时断线：其实可能已经提交成功了。单据行和扣数在同一个事务里，它在就是成功，不能让外面把单子删掉
            try {
                $done = $this->book->doc($this->conn, $this->systemId, $this->recordId) !== null;
            } catch (\Throwable) {
                $done = false;
            }
            if (! $done) {
                throw $e;
            }
            $changed = $this->book->current($this->conn, $ids);
        }
        $this->book->show($this->companyId, $this->conn, $changed);
    }

    private function createIn(\Illuminate\Database\Connection $db, array $ids, \Closure $write): array
    {
        return $db->transaction(function () use ($db, $ids, $write): array {
            // 单子是全新的，单据行不会和别人撞；放在余额前面，和别的路径顺序一样
            $db->table(CounterTables::DOCS)->insert(['system_id' => $this->systemId, 'column_id' => $this->columnId, 'record_id' => $this->recordId, 'state' => 'settled',
                'last_op' => '', 'locks' => json_encode((object) $this->locks), 'created_at' => now(), 'updated_at' => now()]);
            $doc = $this->book->doc($this->conn, $this->systemId, $this->recordId, true);
            $h = $this->book->hold($this->conn, CounterBook::net($this->want, []), $ids, $this->fields, $this->rows, $this->show);
            $this->over = $h['over'];
            $this->overFields = self::fieldsOver($ids, $h['over']);
            $changed = $this->book->apply($this->conn, $doc, $this->want, $this->locks, $ids, $h['holds'], $h['over'], $this->id, $this->reason, $this->actorId);
            $write();

            return $changed;
        }, 3);
    }

    /**
     * 占住。放在所有校验之后、写正文之前。
     *
     * @param  array<string, mixed>  $index  落账时索引行要怎么改；中途断了由恢复任务照着做：{table, id, version: 有没有版本列, status: ?string, event: 要不要补首次提交的记录}
     */
    public function hold(array $index): void
    {
        if (! $this->active()) {
            return;
        }
        $db = DB::connection($this->conn);
        $db->table(CounterTables::DOCS)->insertOrIgnore(['system_id' => $this->systemId, 'column_id' => $this->columnId, 'record_id' => $this->recordId, 'state' => 'settled', 'created_at' => now(), 'updated_at' => now()]);
        $known = $this->book->doc($this->conn, $this->systemId, $this->recordId);
        $ids = $this->book->balanceIds($this->conn, self::keys($this->want + $this->book->counted($this->conn, (int) $known->id)));
        $db->transaction(function () use ($db, $index, $ids): void {
            $doc = $this->book->doc($this->conn, $this->systemId, $this->recordId, true);
            if ($doc->state === 'pending') {
                throw CounterRejected::busy();
            }
            // 正文、账、现在的账，三处必须是同一次操作留下的。读完以后别人又存过，或者读的时候别人正文写了、账还没落
            // （那时账上还没有锁定的规则，照它算会把别人刚扣的退掉），都要重来
            if ((string) $doc->last_op !== $this->seenOp || (string) $doc->last_op !== $this->seenBooked) {
                throw CounterRejected::busy();
            }
            $counted = $this->book->counted($this->conn, (int) $doc->id);
            $old = (array) json_decode((string) ($doc->plan ?? '[]'), true);
            if ($doc->state === 'review') {
                $this->book->release($this->conn, (array) ($old['holds'] ?? []));   // 待核对的单子重新保存：上次占的先放开，按这次的重新占
            }
            $h = $this->book->hold($this->conn, CounterBook::net($this->want, $counted), $ids, $this->fields, $this->rows, $this->show);
            $this->holds = $h['holds'];
            $this->over = $h['over'];
            $this->overFields = self::fieldsOver($ids, $h['over']);
            $db->table(CounterTables::DOCS)->where('id', $doc->id)->update(['state' => 'pending', 'op_id' => $this->id, 'since_ts' => time(), 'updated_at' => now(), 'plan' => json_encode([
                'want' => (object) $this->want, 'locks' => (object) $this->locks, 'holds' => (object) $this->holds, 'over' => $this->over, 'ids' => (object) $ids,
                'index' => $index, 'reason' => $this->reason, 'actor' => $this->actorId, 'prev' => $doc->state === 'review' ? (object) ($old['holds'] ?? []) : null,
            ], JSON_UNESCAPED_UNICODE)]);
        }, 3);
        $this->held = true;
    }

    /** 正文确定没写进去：放开占住的 */
    public function cancel(): void
    {
        if ($this->held) {
            $this->held = false;
            self::undo($this->book, $this->conn, $this->systemId, $this->recordId, $this->id);
        }
    }

    /** 落账，和索引行更新在同一个事务里 */
    public function settle(\Closure $write): void
    {
        if (! $this->active()) {
            $write();

            return;
        }
        $this->events();
        try {
            $changed = self::finish($this->book, $this->conn, $this->systemId, $this->recordId, $this->id, $write);
        } catch (\Throwable $e) {
            // 正文已经写好，占住的还在：恢复任务会照着计划补完，不能告诉用户没存上
            Log::warning('jdy2.counter.settle_failed', ['company_id' => $this->companyId, 'system_id' => $this->systemId, 'record_id' => $this->recordId, 'op' => $this->id, 'error' => $e->getMessage()]);
            throw new CounterRejected(CounterRejected::LATE, $this->reason === 'delete' ? '单子已经删除，数量稍后会自动算好' : '单子已经保存，数量稍后会自动算好，请不要重复提交');
        }
        $this->held = false;
        $this->book->show($this->companyId, $this->conn, $changed);
    }

    /** 返回里多带的提醒：超了但允许存的 */
    public function warnings(): array
    {
        if ($this->over === []) {
            return [];
        }
        $names = [];
        $hit = array_flip($this->overFields);
        foreach ($this->fields as $f) {
            isset($hit[(int) $f->id]) && $f->on_exceed === 'warn' && $names[] = (string) $f->label;
        }

        $names === [] || app(CounterNotifier::class)->exceeded($this->companyId, $this->recordId, array_values(array_unique($names)));

        return $names === [] ? [] : ['counter_warnings' => [['message' => '已经保存，但「'.implode('」「', array_unique($names)).'」超出了限制，请核实']]];
    }

    /**
     * 落账的事务。恢复任务也用它；两边同时做，后到的看到已经落过账就什么都不做。
     *
     * @return array<int, array{field: int, record: string, value: string, seq: int}>
     */
    public static function finish(CounterBook $book, string $conn, int $systemId, string $recordId, string $opId, \Closure $write): array
    {
        return DB::connection($conn)->transaction(static function () use ($book, $conn, $systemId, $recordId, $opId, $write): array {
            $doc = $book->doc($conn, $systemId, $recordId, true);
            // review：保存没断、只是太慢，被恢复任务先标了待核对；现在明细也写完了，照计划落账就对了
            if (! in_array($doc->state, ['pending', 'review'], true) || $doc->op_id !== $opId) {
                if ($doc->last_op === $opId) {
                    return [];
                }
                throw new \RuntimeException('这次操作已经被收尾：'.$doc->state);
            }
            $p = (array) json_decode((string) $doc->plan, true);
            $changed = $book->apply($conn, $doc, $p['want'], $p['locks'], $p['ids'], $p['holds'], $p['over'], $opId, $p['reason'], (int) $p['actor']);
            DB::connection($conn)->table(CounterTables::DOCS)->where('id', $doc->id)->update(['state' => 'settled', 'last_op' => $opId, 'op_id' => '', 'plan' => null, 'note' => '', 'locks' => json_encode((object) $p['locks']), 'since_ts' => 0, 'updated_at' => now()]);
            $write();

            return $changed;
        }, 3);
    }

    public static function undo(CounterBook $book, string $conn, int $systemId, string $recordId, string $opId): bool
    {
        return DB::connection($conn)->transaction(static function () use ($book, $conn, $systemId, $recordId, $opId): bool {
            $doc = $book->doc($conn, $systemId, $recordId, true);
            if ($doc === null || $doc->state !== 'pending' || $doc->op_id !== $opId) {
                return false;
            }
            $p = (array) json_decode((string) $doc->plan, true);
            $book->release($conn, $p['holds']);
            $prev = $p['prev'] ?? null;   // 原来就是待核对的，回到待核对，上次占的照旧占着
            $prev === null || $book->release($conn, array_map(static fn (array $h): array => array_map(static fn (string $n): string => Dec::sub('0', $n), $h), $prev));
            DB::connection($conn)->table(CounterTables::DOCS)->where('id', $doc->id)->update(['state' => $prev === null ? 'settled' : 'review', 'op_id' => '', 'plan' => $prev === null ? null : json_encode(['holds' => (object) $prev]), 'since_ts' => 0, 'updated_at' => now()]);

            return true;
        }, 3);
    }

    private function plan(array $root, array $subs, array $counted): void
    {
        [$rules, $this->fields] = $this->book->load($this->conn, $this->locks);
        $this->rules = $rules;
        $r = CounterCalc::run($rules, $this->fields, $this->recordId, $root, $subs);
        $this->want = $r['amounts'];
        $this->rows = $r['rows'];
        foreach ($rules as $rule) {
            foreach ((array) $rule['config']['lines'] as $l) {   // 管同一个数的规则全打开才说
                $f = (int) $l['field_id'];
                $this->show[$f] = ($this->show[$f] ?? true) && ($rule['config']['show_remaining'] ?? false) === true;
            }
        }
        $this->fieldsOf($counted);
        $this->book->assertTargets($this->conn, $this->want, $counted, $this->fields, $this->rows, $this->recordId);
    }

    /** 以前算过、这次可能要退的那些数 */
    private function fieldsOf(array $counted): void
    {
        $need = array_diff(array_map(static fn (string $k): int => (int) explode(':', $k)[1], array_keys($counted)), array_keys($this->fields));
        if ($need !== []) {
            $this->fields += DB::connection($this->conn)->table(CounterTables::FIELDS)->whereIn('id', array_unique($need))->get()->keyBy('id')->all();
        }
    }

    /** 提交记录的表要先建好：建表会把事务提前提交掉 */
    private function events(): void
    {
        if (RecordEvents::enabledFor($this->companyId)) {
            RecordEvents::createTable($this->conn);
        }
    }

    /** @return array<int, int> 现在启用的规则 => 版本 */
    private static function live(array $rules, string $mode): array
    {
        $out = [];
        foreach ($rules as $r) {
            if ($r->status === 'broken' || $r->status === 'opening' || ($r->status === 'enabled' && $mode === 'pause')) {
                throw $r->status === 'opening' ? CounterRejected::busy() : self::paused();
            }
            if ($r->status === 'enabled') {
                $out[(int) $r->id] = (int) $r->version;
            }
        }

        return $out;
    }

    private static function paused(): CounterRejected
    {
        return new CounterRejected(CounterRejected::PAUSED, '这张表单的数量加减正在维护，暂时不能提交，请稍后再试或联系管理员');
    }

    /** @return list<int> */
    private static function fieldsOver(array $ids, array $over): array
    {
        return array_values(array_unique(array_map(static fn (string $k): int => (int) $k, array_keys(array_intersect($ids, $over)))));
    }

    /** @return list<string> */
    private static function keys(array $amounts): array
    {
        return array_values(array_unique(array_map(static fn (string $k): string => substr($k, strpos($k, ':') + 1), array_keys($amounts))));
    }
}
