<?php

namespace App\Docgen\Auto;

use App\Docgen\Generate\JobStarter;
use App\Docgen\Generate\Planner;
use App\Docgen\Notify\DocgenNotifier; // jdy2-g7: notify
use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgLink;
use App\Models\DgRule;
use App\Models\DgTrigger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 自动生成的第二步：把 dg_triggers 里等处理的一条一条看——该不该生成、生成哪几张——该生成的排成生成任务。
 * 真正建单还是 JobRunner 做，和手工生成走同一条路（防重复键、关系、失败重试都一样）。
 *
 * 一条触发的结局：
 *   queued   排了任务（任务做完以后 JobRunner::settle 把它改成 done 或 failed）
 *   skipped  不用生成：不满足生成条件、已经生成过、规则停用了
 *   failed   没成，要人看：必须有值的字段空着、不知道以谁的名义、来源单据删了、连续生成层数到上限……
 *            规则列表的「最近的自动生成」里看得到原因，改好以后可以点重试
 *   pending  暂时问不到平台：过 auto_retry_seconds 再试，试 auto_max_tries 次还不行就记成 failed
 *
 * 中途断了不会多生成：认领以后 worker 没了，过一会儿会被重新认领；任务的防重复凭证是「触发号 + 第几次重试」，
 * 重做时拿到的是上回排好的那个任务。
 */
class TriggerRunner
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly Planner $planner,
        private readonly JobStarter $starter,
    ) {}

    /**
     * 认领一条等处理的触发。
     * 【跨企业】只取触发号和企业号，取到以后立刻进入那家企业的上下文（run）。
     */
    public function claim(): ?DgTrigger
    {
        $before = now()->subSeconds((int) config('docgen.auto_retry_seconds'));

        return DB::transaction(function () use ($before): ?DgTrigger {
            $candidate = DgTrigger::acrossCompanies()
                ->where('status', DgTrigger::STATUS_PENDING)
                ->where(fn ($q) => $q->whereNull('locked_at')->orWhere('locked_at', '<', $before))
                ->orderBy('id')->limit(1)->lock('FOR UPDATE SKIP LOCKED')
                ->first(['id', 'company_id']);
            if ($candidate === null) {
                return null;
            }
            DgTrigger::acrossCompanies()->whereKey($candidate->id)->update(['locked_at' => now(), 'updated_at' => now()]);

            return DgTrigger::acrossCompanies()->whereKey($candidate->id)->first();
        });
    }

    public function run(DgTrigger $trigger): void
    {
        $this->context->run((int) $trigger->company_id, function () use ($trigger): void {
            try {
                $this->process($trigger);
            } catch (Throwable $e) {
                Log::error('docgen.auto.trigger_crashed', ['company_id' => $trigger->company_id, 'trigger_id' => $trigger->id, 'error' => $e->getMessage()]);
                $this->later($trigger, '处理时出错，稍后再试');
            }
        });
    }

    private function process(DgTrigger $trigger): void
    {
        // 上回已经排好任务、没来得及记下来就断了：接上
        $job = DgJob::query()->where('run_token', $trigger->runToken())->first();
        if ($job !== null) {
            $this->attach($trigger, $job);

            return;
        }

        $rule = DgRule::query()->find($trigger->rule_id);
        if ($rule === null) {
            $this->finish($trigger, DgTrigger::STATUS_SKIPPED, '规则已经删除，没有生成');

            return;
        }

        // 连续自动生成的层数上限：几条规则来回生成（带条件的回头路）时兜底
        $max = (int) config('docgen.auto_max_depth');
        if ($this->depth((int) $trigger->source_system_id, (int) $trigger->source_column_id, (string) $trigger->source_record_id, $max) >= $max) {
            $this->finish($trigger, DgTrigger::STATUS_FAILED, "这张单据已经是连续生成的第 {$max} 层，为防止几条规则来回生成，自动生成停在这里；确实需要的话请手工生成");

            return;
        }

        $finisher = (int) ($trigger->finisher_id ?? 0);
        $plan = $this->planner->planAuto($rule, (string) $trigger->source_record_id, $finisher > 0 ? $finisher : null);
        if ($plan['title'] !== '') {
            $trigger->record_title = mb_substr($plan['title'], 0, 60);
        }
        // 审计：这一步以系统身份读了来源单据（不按某个人的数据范围），请求挂在规则最后修改人名下
        AutoAudit::write('auto_read', [
            'company_id' => (int) $trigger->company_id,
            'trigger_id' => (int) $trigger->id,
            'rule_id' => (int) $rule->id,
            'rule_updated_by' => (int) $rule->updated_by,
            'read_as' => 'system',
            'request_user_id' => (int) $rule->updated_by,
            'source_system_id' => (int) $rule->source_system_id,
            'source_column_id' => (int) $rule->source_column_id,
            'source_record_id' => (string) $trigger->source_record_id,
            'target_system_id' => (int) $rule->target_system_id,
            'target_column_id' => (int) $rule->target_column_id,
            'outcome' => (string) $plan['outcome'],
            'planned_items' => count($plan['items']),
        ]);
        switch ($plan['outcome']) {
            case Planner::SKIP:
                $this->finish($trigger, DgTrigger::STATUS_SKIPPED, $plan['message']);

                return;
            case Planner::FAIL:
                $this->finish($trigger, DgTrigger::STATUS_FAILED, $plan['message']);

                return;
            case Planner::LATER:
                $this->later($trigger, $plan['message']);

                return;
        }

        try {
            $started = $this->starter->start($rule, $plan['items'], $trigger->runToken(), 0, DgJob::TRIGGER_AUTO);
        } catch (\App\Support\Billing\BillingDenied $e) {
            // 套餐：billing 一时不可用（批量）→ 过一会儿再试；功能没开 / 份数用完 → 这次不生成，原因写明
            if ($e->status === 503) {
                $this->later($trigger, '计费服务暂时不可用，稍后再试');
            } else {
                $this->finish($trigger, DgTrigger::STATUS_FAILED, '套餐限制：'.$e->getMessage());
            }

            return;
        }
        if ($started['job'] === null) {
            // 算完到排任务之间被别的任务抢先了，或者规则刚被改过：下一轮重新算
            $this->later($trigger, $started['message']);

            return;
        }
        $this->attach($trigger, $started['job']);
    }

    /** 这条触发对上了一个生成任务：任务已经做完就直接记结果，没做完记成 queued 等它 */
    private function attach(DgTrigger $trigger, DgJob $job): void
    {
        $trigger->job_id = (int) $job->id;
        if ($job->isFinished()) {
            $this->finish($trigger, ...self::outcomeOf($job));

            return;
        }
        $this->finish($trigger, DgTrigger::STATUS_QUEUED, null);
    }

    /**
     * 生成任务结束（或被重新排队）时，把对应的触发改成相应的结局。JobRunner::settle 调。
     * 已经在这家企业的上下文里。
     */
    public static function jobSettled(DgJob $job): void
    {
        if ($job->trigger_type !== DgJob::TRIGGER_AUTO) {
            return;
        }
        [$status, $reason] = $job->isFinished() ? self::outcomeOf($job) : [DgTrigger::STATUS_QUEUED, null];
        DgTrigger::query()->where('job_id', $job->id)
            ->whereIn('status', [DgTrigger::STATUS_QUEUED, DgTrigger::STATUS_DONE, DgTrigger::STATUS_FAILED])
            ->update(['status' => $status, 'reason' => $reason, 'updated_at' => now()]);
    }

    /** @return array{0: string, 1: string|null}  [触发的结局, 原因] */
    private static function outcomeOf(DgJob $job): array
    {
        if ($job->status === DgJob::STATUS_DONE) {
            return [DgTrigger::STATUS_DONE, null];
        }
        $bad = DgJobItem::query()->where('job_id', $job->id)
            ->whereIn('status', [DgJobItem::STATUS_FAILED, DgJobItem::STATUS_UNCERTAIN])
            ->orderBy('seq')->get(['status', 'error']);
        $first = $bad->first();
        $reason = $first === null ? '生成没有完成' : (string) ($first->error ?? '生成没有完成');
        if ($bad->count() > 1) {
            $reason .= '（共 '.$bad->count().' 张没成）';
        }

        return [DgTrigger::STATUS_FAILED, mb_substr($reason, 0, 480)];
    }

    /**
     * 这张单据是连着生成出来的第几层：沿着「它是由哪张单据生成的」往上数，数到头或数到上限为止。
     * 手工生成的那一层也算（只要是规则生成的关系）。
     */
    private function depth(int $systemId, int $columnId, string $recordId, int $max): int
    {
        $depth = 0;
        while ($depth < $max) {
            $parent = DgLink::query()
                ->where('dst_column_id', $columnId)->where('dst_record_id', $recordId)->where('dst_system_id', $systemId)
                ->orderBy('id')->first(['src_system_id', 'src_column_id', 'src_record_id']);
            if ($parent === null) {
                break;
            }
            $depth++;
            $systemId = (int) $parent->src_system_id;
            $columnId = (int) $parent->src_column_id;
            $recordId = (string) $parent->src_record_id;
        }

        return $depth;
    }

    private function finish(DgTrigger $trigger, string $status, ?string $reason): void
    {
        $trigger->forceFill([
            'status' => $status,
            'reason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 480) : null,
            'locked_at' => null,
        ])->save();
        // jdy2-g7: 自动生成还没排成任务就没成，通知发起人和企业管理员（排成任务的由 JobRunner::settle 通知）
        if ($status === DgTrigger::STATUS_FAILED && empty($trigger->job_id)) {
            DocgenNotifier::triggerFailed($trigger, (string) $reason);
        }
    }

    /** 这一回没处理成（问不到平台、被抢先）：留在 pending，过一会儿再试；试太多次就不试了 */
    private function later(DgTrigger $trigger, string $message): void
    {
        $tries = (int) $trigger->tries + 1;
        if ($tries >= (int) config('docgen.auto_max_tries')) {
            $trigger->forceFill(['tries' => $tries])->save();
            $this->finish($trigger, DgTrigger::STATUS_FAILED, ($message !== '' ? $message : '暂时处理不了').'；试了 '.$tries.' 次都没成，可以稍后点重试');

            return;
        }
        // locked_at 留着当「上次试的时间」，claim() 过 auto_retry_seconds 才会再认领
        $trigger->forceFill([
            'tries' => $tries,
            'reason' => $message !== '' ? mb_substr($message, 0, 480) : null,
            'locked_at' => now(),
        ])->save();
    }
}
