<?php

namespace App\Docgen\Writeback;

use App\Docgen\Auto\Turns;
use App\Docgen\Generate\RecordChecks;
use App\Docgen\Generate\ValueMapper;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormAccess;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgLink;
use App\Models\DgRule;
use App\Models\DgWriteback;
use App\Models\DgWritebackMark;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 回写的第二步：把 dg_writebacks 里等处理的一条一条做——
 *   读目标单据 → 判条件 → 顺关系表找上游单据 → 算要写的值 → 调表单服务的内部回写入口。
 *
 * 一条回写的结局：
 *   done     写了（值本来就是这个、有更新的事件已经写过，也算 done，result 里写明）
 *   skipped  不用写：不满足回写条件、往上没有找到那个栏目的单据、规则停用了、目标单据删了
 *   failed   没成，要人看：被写的字段不是只读了、值对不上、表单服务拒绝……
 *            规则列表的「最近的回写」里看得到原因，改好以后可以点重试
 *   pending  暂时问不到平台：过 writeback_retry_seconds 再试，试 writeback_max_tries 次还不行就记成 failed
 *
 * 重做是安全的：写的是「把这个字段设成这个值」，再做一遍结果一样。
 *
 * 先后：同一张上游单据的同一个字段按事件发生的时间写（dg_writeback_marks 记着最后一次是哪个事件写的）；
 * 晚到的旧事件（比如重试一条昨天没成的）见已经有更新的事件写过，就不写那个字段。
 *
 * 保存规则时查过的东西这里按当时的表单定义再核一遍（表单可能重新发布过）：
 * 被写的字段还在不在、是不是还只读、值对不对得上。表单服务的内部入口自己还会再查一遍只读。
 * 读单据、取定义都用规则最后保存人（管理员）的身份，和生成时一样。
 */
class WritebackRunner
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly UpstreamFinder $finder,
        private readonly ValueMapper $mapper,
        private readonly RecordChecks $checks,
        private readonly AfterWriteback $after,
        private readonly SnapshotSync $snapshots,
    ) {}

    /**
     * 认领一条等处理的回写。
     * 【跨企业】只取编号和企业号，取到以后立刻进入那家企业的上下文（run）。
     */
    public function claim(): ?DgWriteback
    {
        $before = now()->subSeconds((int) config('docgen.writeback_retry_seconds'));

        // 企业之间轮流：一家积压很多时，别家不用等它做完
        $row = Turns::claim(static fn (): Builder => DgWriteback::acrossCompanies()->where('status', DgWriteback::STATUS_PENDING)
            ->where(static fn ($q) => $q->whereNull('locked_at')->orWhere('locked_at', '<', $before)), 'writeback');

        return $row instanceof DgWriteback ? $row : null;
    }

    public function run(DgWriteback $wb): void
    {
        $this->context->run((int) $wb->company_id, function () use ($wb): void {
            try {
                $this->process($wb);
            } catch (Throwable $e) {
                Log::error('docgen.writeback.crashed', ['company_id' => $wb->company_id, 'writeback_id' => $wb->id, 'error' => $e->getMessage()]);
                $this->later($wb, '处理时出错，稍后再试');
            }
        });
    }

    private function process(DgWriteback $wb): void
    {
        $rule = DgRule::query()->find($wb->rule_id);
        if ($rule === null) {
            $this->finish($wb, DgWriteback::STATUS_SKIPPED, '规则已经删除，没有回写');

            return;
        }
        if ($rule->status !== DgRule::STATUS_ENABLED) {
            $this->finish($wb, DgWriteback::STATUS_SKIPPED, '规则已经停用，没有回写');

            return;
        }
        if (($shut = app(\App\Docgen\Platform\ShutSystems::class)->why((int) $rule->updated_by, [(int) $rule->source_system_id => '来源', (int) $rule->target_system_id => '目标'])) !== null) { // jdy2-close: writeback
            $this->finish($wb, DgWriteback::STATUS_SKIPPED, $shut['message']);

            return;
        }
        if (\App\Release\CompanyFrozen::why((int) $wb->company_id) !== null) { // jdy2-freeze: writeback
            $this->finish($wb, DgWriteback::STATUS_SKIPPED, '企业已冻结，没有回写');

            return;
        }
        $entry = RuleConfig::writeback($rule->config, (string) $wb->wb_key);
        if ($entry === null || $entry['on'] !== $wb->event) {
            $this->finish($wb, DgWriteback::STATUS_SKIPPED, '规则里已经没有这一条回写，没有回写');

            return;
        }
        $admin = (int) $rule->updated_by;

        // 目标单据（触发这次回写的那一张）
        $dst = $this->catalog($admin, (int) $rule->target_system_id, (int) $rule->target_column_id);
        if ($dst === null) {
            $this->later($wb, '读不到目标表单现在的定义（没有发布，或者规则的保存人已经没有它的设计权限）');

            return;
        }
        try {
            $detail = $this->forms->detail($admin, (int) $rule->target_system_id, $dst['definition_id'], (string) $wb->dst_record_id, FormAccess::system());
        } catch (Throwable) {
            $this->later($wb, '表单服务暂时不可用');

            return;
        }
        if ($detail === null) {
            $this->finish($wb, DgWriteback::STATUS_SKIPPED, '触发回写的那张单据已经不存在（被删除了），没有回写');

            return;
        }
        $root = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];
        $title = $dst['catalog']->recordTitle($root);
        if ($title !== '') {
            $wb->record_title = mb_substr($title, 0, 60);
        }
        if (! $this->checks->conditionsMet($entry['conditions'], $dst['catalog'], $root)) {
            $this->finish($wb, DgWriteback::STATUS_SKIPPED, '不满足回写条件，没有回写');

            return;
        }

        // 写到哪几张
        $upstreams = $this->finder->find($rule, $entry['to'], (string) $wb->dst_record_id);
        if ($upstreams === []) {
            $this->finish($wb, DgWriteback::STATUS_SKIPPED, $entry['to']['kind'] === 'ancestor'
                ? '顺着关系往上没有找到要写的那个栏目的单据，没有回写'
                : '没有找到这张单据的来源单据（关系已作废？），没有回写');

            return;
        }
        $upSystem = $entry['to']['kind'] === 'ancestor' ? (int) $entry['to']['system_id'] : (int) $rule->source_system_id;
        $upColumn = $entry['to']['kind'] === 'ancestor' ? (int) $entry['to']['column_id'] : (int) $rule->source_column_id;
        $up = $this->catalog($admin, $upSystem, $upColumn);
        if ($up === null) {
            $this->later($wb, '读不到被写的表单现在的定义（没有发布，或者规则的保存人已经没有它的设计权限）');

            return;
        }

        // 写什么。和哪一张上游单据无关的值先算好；个数要到每一张上再数
        $at = CarbonImmutable::createFromTimestamp(($wb->event_at ?? $wb->created_at)->getTimestamp(), 'Asia/Shanghai');
        $fixed = [];
        $counts = [];
        $labels = [];
        foreach ($entry['sets'] as $set) {
            $field = $up['catalog']->get($set['field']);
            if ($field === null) {
                $this->finish($wb, DgWriteback::STATUS_FAILED, '被写的表单改过了，规则里要写的一个字段已经不在；请管理员重新保存规则');

                return;
            }
            if (($problem = $up['catalog']->writebackProblem($set['field'])) !== null) {
                $this->finish($wb, DgWriteback::STATUS_FAILED, "被写的表单改过了：「{$field['label']}」{$problem}");

                return;
            }
            $labels[$field['code']] = $field['label'];
            $kind = (string) ($set['value']['kind'] ?? '');
            if ($kind === 'count') {
                $counts[$field['code']] = (string) ($set['value']['of'] ?? RuleConfig::ON_GENERATED);

                continue;
            }
            $now = $at->format($this->mapper->phpDateFormat($field['format']));
            if ($kind === 'const') {
                [$value, $problem] = $this->mapper->checkTarget($set['value']['value'] ?? null, $field);
            } elseif ($kind === 'now') {
                [$value, $problem] = [$now, null];
            } elseif ($kind === 'target') {
                $from = $dst['catalog']->get((string) ($set['value']['field'] ?? ''));
                if ($from === null) {
                    $this->finish($wb, DgWriteback::STATUS_FAILED, "目标表单改过了：「{$field['label']}」要取的字段已经不在；请管理员重新保存规则");

                    return;
                }
                [$value, $problem] = $this->mapper->fit($this->mapper->read($root, $from), $from, $field);
                if ($problem === null && $value === null && ($set['value']['or'] ?? '') === 'now' && $field['type'] === 'date_time') {
                    $value = $now;
                }
            } else {
                [$value, $problem] = [null, "「{$field['label']}」没有选写成什么"];
            }
            if ($problem !== null) {
                $this->finish($wb, DgWriteback::STATUS_FAILED, $problem);

                return;
            }
            if ($value === null) {
                // 要取的那一项在目标单据上是空的：这个字段不写（不拿空值去盖上游已有的内容）
                continue;
            }
            $fixed[$field['code']] = $field['type'] === 'number' && is_string($value) ? $value + 0 : $value;
        }

        $result = [];
        foreach ($upstreams as $upstream) {
            $set = $fixed;
            foreach ($counts as $code => $of) {
                $set[$code] = $this->count($rule, $wb, $upstream['record_id'], $of);
            }
            if ($set === []) {
                $result[] = ['record_id' => $upstream['record_id'], 'at' => [(int) $upstream['system_id'], (int) $upstream['column_id']], 'set' => (object) [], 'changed' => [], 'note' => '要取的内容是空的，没有写'];

                continue;
            }
            $written = $this->write($wb, $upstream, $up['definition_id'], $set);
            if ($written['outcome'] === FormsClient::RETRY) {
                $this->later($wb, $written['message']);

                return;
            }
            if ($written['outcome'] === FormsClient::INVALID) {
                $wb->result = $result;
                $this->finish($wb, DgWriteback::STATUS_FAILED, $written['message']);

                return;
            }
            // 给人看的：写了哪张单据的哪些字段（labels 是字段的名称，界面上不显示存储标识）
            $result[] = ['record_id' => $upstream['record_id'], 'at' => [(int) $upstream['system_id'], (int) $upstream['column_id']], 'set' => $set, 'labels' => array_intersect_key($labels, $set), 'changed' => $written['changed']]
                + ($written['note'] !== '' ? ['note' => $written['note']] : []);
        }

        $wb->result = $result;
        $this->finish($wb, DgWriteback::STATUS_DONE, null);
    }

    /**
     * 往一张上游单据上写。同一张单据同一个字段，比这次更新的事件已经写过的不写。
     *
     * 先后记号和写入放在一个事务里、记号那几行先锁住：两个 worker 同时写同一张单据时，后拿到锁的那个
     * 看到的是前一个写完以后的记号，不会让旧事件盖掉新事件。
     *
     * @param  array{system_id: int, column_id: int, record_id: string}  $upstream
     * @param  array<string, mixed>  $set  字段 code => 值
     * @return array{outcome: string, changed: list<string>, note: string, message: string}
     */
    private function write(DgWriteback $wb, array $upstream, int $definitionId, array $set): array
    {
        $where = ['system_id' => $upstream['system_id'], 'column_id' => $upstream['column_id'], 'record_id' => $upstream['record_id']];
        $ts = ($wb->event_at ?? $wb->created_at)->getTimestamp();
        $rank = $wb->eventRank();

        // 没有记号的字段先补上一行空的（事务里才有东西可锁）
        $have = DgWritebackMark::query()->where($where)->whereIn('field_code', array_keys($set))->pluck('field_code')->all();
        foreach (array_diff(array_keys($set), $have) as $code) {
            try {
                DgWritebackMark::query()->create($where + ['field_code' => $code]);
            } catch (UniqueConstraintViolationException) {
                // 另一个 worker 刚补过
            }
        }

        $done = DB::transaction(function () use ($wb, $upstream, $definitionId, $set, $where, $ts, $rank): array {
            $marks = DgWritebackMark::query()->where($where)->whereIn('field_code', array_keys($set))->lockForUpdate()->get()->keyBy('field_code');
            $stale = [];
            foreach (array_keys($set) as $code) {
                $mark = $marks->get($code);
                if ($mark !== null && (int) $mark->writeback_id !== (int) $wb->id
                    && ((int) $mark->event_ts > $ts || ((int) $mark->event_ts === $ts && (int) $mark->event_rank > $rank))) {
                    $stale[] = $code;
                }
            }
            $fresh = array_diff_key($set, array_flip($stale));
            $note = $stale === [] ? '' : '有 '.count($stale).' 个字段已经被更新的事件写过，没有再写';
            if ($fresh === []) {
                return ['outcome' => FormsClient::WRITTEN, 'changed' => [], 'note' => $note, 'message' => ''];
            }
            $written = $this->forms->internalWrite($upstream['system_id'], $upstream['column_id'], $definitionId, $upstream['record_id'], $fresh);
            if ($written['outcome'] === FormsClient::GONE) {
                // 上游的这一张被删了：别的几张照写，这一张记一笔
                return ['outcome' => FormsClient::GONE, 'changed' => [], 'note' => '这张单据已经不存在，没有写', 'message' => ''];
            }
            if ($written['outcome'] !== FormsClient::WRITTEN) {
                return ['outcome' => $written['outcome'], 'changed' => [], 'note' => '', 'message' => $written['message']];
            }
            foreach (array_keys($fresh) as $code) {
                $marks->get($code)?->forceFill(['event_ts' => $ts, 'event_rank' => $rank, 'writeback_id' => (int) $wb->id])->save();
            }
            // 审批实例里存的那份单据内容也要跟上（审批中心的详情回的是那一份）：先记账，提交以后马上同步
            SnapshotSync::queue($upstream['system_id'], $upstream['column_id'], $upstream['record_id'], $fresh);

            return ['outcome' => FormsClient::WRITTEN, 'changed' => $written['changed'], 'note' => $note, 'message' => '', 'sync' => true];
        });

        if ($done['sync'] ?? false) {
            // 同步不成不影响回写：记着账，worker 隔一会儿再补
            $this->snapshots->flushRecord($upstream['system_id'], $upstream['column_id'], $upstream['record_id']);
        }
        unset($done['sync']);

        if ($done['changed'] !== []) {
            // 接点：这张单据刚被回写了（「跟随来源」从这里接）。它出错不影响回写本身
            try {
                $this->after->recordWritten($upstream['system_id'], $upstream['column_id'], $upstream['record_id'], $done['changed']);
            } catch (Throwable $e) {
                Log::warning('docgen.writeback.after_failed', ['company_id' => $wb->company_id, 'writeback_id' => $wb->id, 'error' => $e->getMessage()]);
            }
        }

        return $done;
    }

    /**
     * 个数：这张来源单据按这条规则生成出来的单据有几张（generated），其中几张的流程通过了 / 被拒绝了。
     * 「通过了几张」数的是登记过这个事件的回写（同一条回写、同一个事件），所以只能数和这条回写同一个时机的。
     */
    private function count(DgRule $rule, DgWriteback $wb, string $sourceRecordId, string $of): int
    {
        $made = DgLink::query()->where('rule_id', $rule->id)->where('src_record_id', $sourceRecordId)
            ->where('src_column_id', (int) $rule->source_column_id)->where('status', DgLink::STATUS_ACTIVE)
            ->pluck('dst_record_id')->unique()->values()->all();
        if ($of === RuleConfig::ON_GENERATED || $made === []) {
            return count($made);
        }

        return DgWriteback::query()->where('rule_id', $rule->id)->where('wb_key', $wb->wb_key)->where('event', $of)
            ->whereIn('dst_record_id', $made)->distinct()->count('dst_record_id');
    }

    /**
     * 一个栏目现在发布的表单：定义号 + 字段目录。读不到返回 null。
     *
     * @return array{definition_id: int, catalog: FieldCatalog}|null
     */
    private function catalog(int $adminUserId, int $systemId, int $columnId): ?array
    {
        $definitionId = $this->company->publishedDefinitionId($adminUserId, $systemId, $columnId);
        $schema = $definitionId === null ? null : $this->forms->fieldSchema($adminUserId, $systemId, $definitionId);

        return $schema === null ? null : ['definition_id' => (int) $definitionId, 'catalog' => new FieldCatalog($schema)];
    }

    private function finish(DgWriteback $wb, string $status, ?string $reason): void
    {
        $wb->forceFill([
            'status' => $status,
            'reason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 480) : null,
            'locked_at' => null,
        ])->save();
    }

    /** 这一回没做成（问不到平台）：留在 pending，过一会儿再试；试太多次就不试了 */
    private function later(DgWriteback $wb, string $message): void
    {
        $tries = (int) $wb->tries + 1;
        if ($tries >= (int) config('docgen.writeback_max_tries')) {
            $wb->forceFill(['tries' => $tries])->save();
            $this->finish($wb, DgWriteback::STATUS_FAILED, ($message !== '' ? $message : '暂时处理不了').'；试了 '.$tries.' 次都没成，可以稍后点重试');

            return;
        }
        // locked_at 留着当「上次试的时间」，claim() 过 writeback_retry_seconds 才会再认领
        $wb->forceFill([
            'tries' => $tries,
            'reason' => $message !== '' ? mb_substr($message, 0, 480) : null,
            'locked_at' => now(),
        ])->save();
    }
}
