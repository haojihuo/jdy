<?php

namespace App\Docgen\Writeback;

use App\Docgen\Platform\WorkflowClient;
use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgSnapSync;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 回写以后，把审批实例里存的那份单据内容上的同名字段也改过来。
 *
 * 为什么要有：流程表单提交时，审批服务把当时的单据内容存了一份在审批实例上（form_data），
 * 审批中心的详情接口回的是这一份。回写改的是表单服务里的记录，这一份不会跟着变——
 * 不同步的话，「已办 / 我发起的」里这张单据的回写字段永远是流程启动时的值。
 *
 * 做法：回写写成了就在这边记一行（queue，和回写的先后记号在同一个事务里，回写在、这一行就在），
 * 事务提交以后马上同步一次（flush）；没同步成的 worker 隔一会儿再试（claim / run）。
 * 同步不成不影响回写本身：回写照样算写成了。
 *
 * 同步是「把这几个字段设成这几个值」，再做一遍结果一样。一条记录只有一行，后写的值盖先写的；
 * 同步期间又有新的回写进来（rev 变了），这一趟不算完，下一趟带着新的值再同步。
 */
class SnapshotSync
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly WorkflowClient $workflow,
    ) {}

    /**
     * 登记：这条记录的这几个字段刚被回写了。已经在这家企业的上下文里；可以在事务里调。
     *
     * @param  array<string, mixed>  $set  字段 code => 值
     */
    public static function queue(int $systemId, int $columnId, string $recordId, array $set): void
    {
        if ($set === []) {
            return;
        }
        $where = ['system_id' => $systemId, 'column_id' => $columnId, 'record_id' => $recordId];
        $row = DgSnapSync::query()->where($where)->lockForUpdate()->first();
        if ($row === null) {
            try {
                DgSnapSync::query()->create($where + ['fields' => $set, 'rev' => 1, 'status' => DgSnapSync::STATUS_PENDING]);

                return;
            } catch (UniqueConstraintViolationException) {
                // 另一个 worker 刚登记过同一条记录：接在它后面
                $row = DgSnapSync::query()->where($where)->lockForUpdate()->first();
                if ($row === null) {
                    return;
                }
            }
        }
        // 上一趟已经同步完的不用再带；没同步完的接着带上
        $pending = $row->status === DgSnapSync::STATUS_DONE ? [] : (is_array($row->fields) ? $row->fields : []);
        $row->forceFill([
            'fields' => array_merge($pending, $set),
            'rev' => (int) $row->rev + 1,
            'status' => DgSnapSync::STATUS_PENDING,
            'tries' => 0,
            'reason' => null,
            'locked_at' => null,
        ])->save();
    }

    /** 马上同步这条记录（回写的事务提交以后调）。已经在这家企业的上下文里。出什么错都不往外抛 */
    public function flushRecord(int $systemId, int $columnId, string $recordId): void
    {
        try {
            $row = DgSnapSync::query()->where(['system_id' => $systemId, 'column_id' => $columnId, 'record_id' => $recordId])
                ->where('status', DgSnapSync::STATUS_PENDING)->first();
            if ($row !== null) {
                $this->flush($row);
            }
        } catch (Throwable $e) {
            Log::warning('docgen.snapshot.flush_failed', ['company_id' => $this->context->id(), 'record_id' => $recordId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * 认领一条等同步的。
     * 【跨企业】只取编号和企业号，取到以后立刻进入那家企业的上下文（run）。
     */
    public function claim(): ?DgSnapSync
    {
        $before = now()->subSeconds((int) config('docgen.snapshot_retry_seconds'));

        return DB::transaction(function () use ($before): ?DgSnapSync {
            $candidate = DgSnapSync::acrossCompanies()
                ->where('status', DgSnapSync::STATUS_PENDING)
                ->where(fn ($q) => $q->whereNull('locked_at')->orWhere('locked_at', '<', $before))
                ->orderBy('id')->limit(1)->lock('FOR UPDATE SKIP LOCKED')
                ->first(['id', 'company_id']);
            if ($candidate === null) {
                return null;
            }
            DgSnapSync::acrossCompanies()->whereKey($candidate->id)->update(['locked_at' => now(), 'updated_at' => now()]);

            return DgSnapSync::acrossCompanies()->whereKey($candidate->id)->first();
        });
    }

    public function run(DgSnapSync $row): void
    {
        $this->context->run((int) $row->company_id, function () use ($row): void {
            try {
                $this->flush($row);
            } catch (Throwable $e) {
                Log::warning('docgen.snapshot.crashed', ['company_id' => $row->company_id, 'sync_id' => $row->id, 'error' => $e->getMessage()]);
                DgSnapSync::query()->whereKey($row->id)->update(['locked_at' => now()]);
            }
        });
    }

    /** 同步一趟：成了记 done；没成留在 pending，过 snapshot_retry_seconds 再试，试太多次就不试了 */
    private function flush(DgSnapSync $row): bool
    {
        $fields = is_array($row->fields) ? $row->fields : [];
        if ($fields === []) {
            DgSnapSync::query()->whereKey($row->id)->where('rev', (int) $row->rev)
                ->update(['status' => DgSnapSync::STATUS_DONE, 'locked_at' => null, 'updated_at' => now()]);

            return true;
        }
        $result = $this->workflow->syncSnapshot((int) $row->system_id, (int) $row->column_id, (string) $row->record_id, $fields);
        if ($result['ok']) {
            // rev 没变才算完：同步期间又登记了新的值，就留着让下一趟带上新的再同步
            DgSnapSync::query()->whereKey($row->id)->where('rev', (int) $row->rev)
                ->update(['status' => DgSnapSync::STATUS_DONE, 'reason' => null, 'locked_at' => null, 'updated_at' => now()]);

            return true;
        }
        $tries = (int) $row->tries + 1;
        $giveUp = $tries >= (int) config('docgen.snapshot_max_tries');
        DgSnapSync::query()->whereKey($row->id)->where('rev', (int) $row->rev)->update([
            'tries' => $tries,
            'status' => $giveUp ? DgSnapSync::STATUS_FAILED : DgSnapSync::STATUS_PENDING,
            'reason' => mb_substr($result['message'], 0, 280),
            // locked_at 留着当「上次试的时间」，claim() 过 snapshot_retry_seconds 才会再认领
            'locked_at' => now(),
            'updated_at' => now(),
        ]);

        return false;
    }
}
