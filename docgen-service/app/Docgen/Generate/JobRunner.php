<?php

namespace App\Docgen\Generate;

use App\Docgen\Auto\AutoAudit;
use App\Docgen\Auto\TriggerRunner;
use App\Docgen\Auto\Turns;
use App\Docgen\Notify\DocgenNotifier; // jdy2-g7: notify
use App\Docgen\Billing\DocgenBilling;
use App\Docgen\Merge\FollowRunner;
use App\Docgen\Merge\MergeLinks;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Platform\PlatformUnavailable;
use App\Docgen\Tenancy\CompanyContext;
use App\Docgen\Writeback\WritebackRegistrar;
use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgLink;
use App\Models\DgRule;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * worker：认领任务，一张一张建单，建成一张记一条关系。
 *
 * 平台没有跨库事务（表单服务的记录在 Mongo，关系在这边的 MySQL），所以做法是：
 *   先带着防重复键去建单 → 建成了再记关系。中间断在哪儿都能重做：
 *   同一个键再去建，表单服务回的是上次那一条（replayed），不会多出一张；
 *   关系表 (company_id, link_key) 唯一，重复记会被挡住。
 */
class JobRunner
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly FollowRunner $follow,
        private readonly DocgenBilling $billing,
    ) {}

    private int $streak = 0;

    /**
     * 认领一个任务：排队中的，或者上一个 worker 中途没了（心跳超时）的。
     * 手工点的、审批触发的先来，「表单提交后」生成的排在后面；同一类里企业之间轮流，
     * 同一家企业里最久没轮到的先来（刚做完一段放回去的排到后面）。
     * 一家企业同时只跑 max_running_jobs_per_company 个，免得一家把队列占满。
     * 【跨企业】只取任务号和企业号，取到以后立刻进入那家企业的上下文。
     */
    public function claim(): ?DgJob
    {
        for ($try = 0; $try < 5; $try++) {
            $next = $this->next();
            if ($next === null) {
                return null;
            }
            if (($job = $this->take((int) $next->id, (int) $next->company_id)) !== null) {
                $this->streak = (int) $job->lane === DgJob::LANE_FIRST ? $this->streak + 1 : 0;

                return $job;
            }
        }

        return null;
    }

    private function stale(): CarbonInterface
    {
        return now()->subSeconds((int) config('docgen.job_stale_seconds'));
    }

    /** 能认领的：排队中（平台不可用时挂起的，要等到点）；或者认领了却很久没有心跳的 */
    private function claimable(Builder $q, string $status): Builder
    {
        return $q->where('status', $status)->where(fn ($w) => $status === DgJob::STATUS_QUEUED
            ? $w->whereNull('locked_at')->orWhere('locked_at', '<=', now())
            : $w->where('locked_at', '<', $this->stale()));
    }

    /** 轮到哪一个（还没认领） */
    private function next(): ?DgJob
    {
        $busy = DgJob::acrossCompanies()->where('status', DgJob::STATUS_RUNNING)->where('locked_at', '>=', $this->stale())
            ->groupBy('company_id')->havingRaw('COUNT(*) >= ?', [max(1, (int) config('docgen.max_running_jobs_per_company'))])->pluck('company_id')->all();
        // 做到一半没人管的先接上（单据可能已经建了一半）
        $stuck = $this->claimable(DgJob::acrossCompanies(), DgJob::STATUS_RUNNING)->whereNotIn('company_id', $busy)->orderBy('id')->first(['id', 'company_id']);
        if ($stuck !== null) {
            return $stuck;
        }
        $lanes = $this->streak >= Turns::YIELD_AFTER ? [DgJob::LANE_SUBMITTED, DgJob::LANE_FIRST] : [DgJob::LANE_FIRST, DgJob::LANE_SUBMITTED];
        foreach ($lanes as $lane) {
            $row = Turns::next($this->claimable(DgJob::acrossCompanies(), DgJob::STATUS_QUEUED)->where('lane', $lane)->whereNotIn('company_id', $busy), 'job:'.$lane, 'updated_at');
            if ($row instanceof DgJob) {
                return $row;
            }
        }

        return null;
    }

    /** 认领它。被别人抢先、或这家企业刚好有别的任务在跑，返回 null */
    private function take(int $id, int $companyId): ?DgJob
    {
        // 几个 worker 同时要认领同一家企业的任务：先锁住这家最早那个没做完的任务，一个一个来
        $first = DgJob::acrossCompanies()->where('company_id', $companyId)->whereIn('status', [DgJob::STATUS_QUEUED, DgJob::STATUS_RUNNING])->min('id');

        return DB::transaction(function () use ($id, $companyId, $first): ?DgJob {
            DgJob::acrossCompanies()->whereKey($first ?? $id)->lockForUpdate()->first(['id']);
            $busy = DgJob::acrossCompanies()->where('company_id', $companyId)->where('id', '!=', $id)
                ->where('status', DgJob::STATUS_RUNNING)->where('locked_at', '>=', $this->stale())->count();
            if ($busy >= max(1, (int) config('docgen.max_running_jobs_per_company'))) {
                return null;
            }
            $set = ['status' => DgJob::STATUS_RUNNING, 'locked_at' => now(), 'started_at' => DB::raw('COALESCE(started_at, '.DB::getPdo()->quote(now()->format('Y-m-d H:i:s')).')'), 'updated_at' => now()];
            foreach ([DgJob::STATUS_QUEUED, DgJob::STATUS_RUNNING] as $status) {
                if ($this->claimable(DgJob::acrossCompanies()->whereKey($id), $status)->update($set) === 1) {
                    return DgJob::acrossCompanies()->whereKey($id)->first();
                }
            }

            return null;
        }, 3);
    }

    public function run(DgJob $job): void
    {
        $this->context->run((int) $job->company_id, function () use ($job): void {
            try {
                $this->process($job);
            } catch (Throwable $e) {
                // 留在 running：心跳超时以后会被重新认领，做过的明细不会重做
                Log::error('docgen.job.crashed', ['company_id' => $job->company_id, 'job_id' => $job->id, 'error' => $e->getMessage()]);
            }
        });
    }

    private function process(DgJob $job): void
    {
        $rule = $job->rule_snapshot;
        $live = DgRule::query()->whereKey($job->rule_id)->first();
        $ruleOn = $live !== null && $live->status === DgRule::STATUS_ENABLED;
        $members = [];

        // 上一个 worker 做到一半的明细（running）接着做：防重复键没变，不会多建
        $items = DgJobItem::query()->where('job_id', $job->id)
            ->whereIn('status', [DgJobItem::STATUS_PENDING, DgJobItem::STATUS_RUNNING])
            ->orderBy('seq')->get();

        // jdy2-close: job —— 排好以后系统关了 / 删了：不再建单
        $shut = null;
        if ($ruleOn && $items->isNotEmpty()) {
            try {
                $shut = app(\App\Docgen\Platform\ShutSystems::class)->why((int) $live->updated_by, [(int) $live->source_system_id => '来源', (int) $live->target_system_id => '目标']);
            } catch (PlatformUnavailable) {
                if ($this->hold($job)) {
                    return;
                }
                $shut = ['message' => PlatformUnavailable::MESSAGE.'，没有生成；可以稍后重试'];
            }
        }
        if ($shut !== null) {
            foreach ($items as $item) {
                $this->finishItem($item, DgJobItem::STATUS_FAILED, $shut['message']);
            }
            $this->settle($job);

            return;
        }

        // jdy2-freeze: job —— 排好以后企业停用了：不再建单。续费后可以点重试
        if ($items->isNotEmpty() && \App\Release\CompanyFrozen::why((int) $job->company_id) !== null) {
            foreach ($items as $item) {
                $this->finishItem($item, DgJobItem::STATUS_FAILED, '企业已冻结，没有生成；续费后可以重试');
            }
            $this->settle($job);

            return;
        }

        // 一次最多做几张就放回去排队（手工批量的也一样）：别的企业、本企业后来的任务不用等它整个做完
        $slice = max(1, (int) config('docgen.job_slice'));
        foreach ($items as $item) {
            if ($slice-- <= 0) {
                break;
            }
            if (! $ruleOn) {
                $this->finishItem($item, DgJobItem::STATUS_FAILED, DgJobItem::RULE_OFF);

                continue;
            }
            $actor = (int) $item->actor_user_id;
            try {
                $members[$actor] ??= $this->company->strictly(fn (): bool => $this->company->isMember($actor));
            } catch (PlatformUnavailable) {
                // 问不到 ≠ 离职：整个任务挂起，过一会儿接着做；试太多次才算没成
                if ($this->hold($job)) {
                    return;
                }
                $this->finishItem($item, DgJobItem::STATUS_FAILED, PlatformUnavailable::MESSAGE.'，没能核对生成人，没有生成；可以稍后重试');

                continue;
            }
            if (! $members[$actor]) {
                $this->finishItem($item, DgJobItem::STATUS_FAILED, '生成人已经不是本企业的成员，没有生成');

                continue;
            }
            if (! $this->runItem($job, $item, $rule)) {
                return;   // 表单服务暂时不可用，任务已经挂起
            }
            DgJob::query()->whereKey($job->id)->update(['locked_at' => now()]);
        }

        $this->settle($job);
    }

    /**
     * 平台暂时不可用：任务放回队列，过 job_hold_seconds 才会再被认领。试得太多了返回 false，由调用方记成没成。
     */
    private function hold(DgJob $job): bool
    {
        $key = 'docgen:job:held:'.$job->id;
        $held = (int) Cache::get($key, 0) + 1;
        if ($held > ($job->trigger_type === DgJob::TRIGGER_AUTO ? (int) config('docgen.job_hold_max') : 4)) {
            return false;
        }
        Cache::put($key, $held, 3600);
        DgJob::query()->whereKey($job->id)->update(['status' => DgJob::STATUS_QUEUED, 'locked_at' => now()->addSeconds((int) config('docgen.job_hold_seconds'))]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $rule  任务里存的规则快照
     * @return bool  false = 表单服务暂时不可用，任务挂起了，后面的先不做
     */
    private function runItem(DgJob $job, DgJobItem $item, array $rule): bool
    {
        $merge = is_array($item->payload['merge'] ?? null) ? $item->payload['merge'] : null;
        if ($merge !== null) {
            // 并单：关系是一条来源一行、共用这次合并的身份。已经转正了 = 上回建成了、没来得及改明细
            $made = MergeLinks::doneRecord((string) $item->link_key);
            if ($made !== null) {
                $this->finishItem($item, DgJobItem::STATUS_DONE, null, $made);
                $this->lateTotals($job, $rule, $made, $merge);

                return true;
            }
            if (! MergeLinks::reserved((string) $item->link_key)) {
                $this->finishItem($item, DgJobItem::STATUS_FAILED, '这次合并的占位已经不在（排队期间被作废了），请重新预览后再生成');

                return true;
            }
        }
        // 关系已经在了（另一个任务抢先建成，或者上回建成了、记完关系没来得及改明细）
        $link = $merge !== null ? null : DgLink::query()->where('link_key', $item->link_key)->first();
        if ($link !== null) {
            if ($link->status === DgLink::STATUS_ACTIVE) {
                $this->finishItem($item, DgJobItem::STATUS_DONE, self::notesOf($item), (string) $link->dst_record_id);
            } else {
                $this->finishItem($item, DgJobItem::STATUS_FAILED, '这张单据的关系在排队期间被作废了，请重新预览后再生成');
            }

            return true;
        }

        // 自动生成的没成会挂起再试（hold），这里不多等，别占着 worker
        $maxTries = max(1, min((int) config('docgen.item_max_attempts'), $job->trigger_type === DgJob::TRIGGER_AUTO ? 2 : PHP_INT_MAX));
        $values = is_array($item->payload['root_values'] ?? null) ? $item->payload['root_values'] : [];
        // 整表带过去的子表（按目标子表的 id 分桶）；老任务的明细里没有这一项
        $subforms = is_array($item->payload['subform_values'] ?? null) ? $item->payload['subform_values'] : [];
        $result = null;
        while ((int) $item->tries < $maxTries) {
            $item->forceFill(['status' => DgJobItem::STATUS_RUNNING, 'tries' => (int) $item->tries + 1])->save();
            $result = $this->forms->internalCreate(
                (int) $item->actor_user_id,
                (int) $rule['target_system_id'],
                (int) $rule['target_definition_id'],
                (string) ($rule['config']['submit_mode'] ?? 'submit'),
                $values,
                $subforms,
                $item->idemKey(),
                (string) self::notesOf($item),
            );
            if (! in_array($result['outcome'], [FormsClient::RETRY, FormsClient::IN_PROGRESS], true)) {
                break;
            }
            DgJob::query()->whereKey($job->id)->update(['locked_at' => now()]);
            sleep(min(8, 2 * (int) $item->tries));
        }

        if ($job->trigger_type === DgJob::TRIGGER_AUTO && in_array($result['outcome'] ?? FormsClient::RETRY, [FormsClient::RETRY, FormsClient::IN_PROGRESS], true) && $this->hold($job)) {
            // 自动生成没有人在等：不记失败，过一会儿带着同一个防重复键再建
            $item->forceFill(['status' => DgJobItem::STATUS_PENDING, 'tries' => 0])->save();

            return false;
        }
        switch ($result['outcome'] ?? FormsClient::RETRY) {
            case FormsClient::CREATED:
            case FormsClient::REPLAYED:
                // 套餐：建成一张记一份（幂等键 = 这张单据给表单服务的防重复键，重放不重复记）
                $this->billing->docCreated($job, $item, (string) $result['record_id']);
                if ($merge !== null) {
                    $this->recordMerge($job, $item, $rule, (string) $result['record_id'], $result['approval'], $merge);
                    break;
                }
                $this->recordLink($job, $item, $rule, (string) $result['record_id'], $result['approval']);
                break;
            case FormsClient::UNCERTAIN:
                $this->finishItem($item, DgJobItem::STATUS_UNCERTAIN, $result['message']);
                break;
            case FormsClient::INVALID:
                $this->finishItem($item, DgJobItem::STATUS_FAILED, $result['message']);
                break;
            default:
                $this->finishItem($item, DgJobItem::STATUS_FAILED, '表单服务暂时不可用（'.($result['message'] ?? '').'），可以稍后重试');
        }

        if ($job->trigger_type === DgJob::TRIGGER_AUTO) {
            // 审计：自动生成往目标栏目写了什么（或者没写成）。只记编号和结局，不记字段值
            AutoAudit::write('auto_write', [
                'company_id' => (int) $job->company_id,
                'job_id' => (int) $job->id,
                'item_id' => (int) $item->id,
                'rule_id' => (int) ($rule['id'] ?? 0),
                'created_as_user_id' => (int) $item->actor_user_id,
                'source_system_id' => (int) ($rule['source_system_id'] ?? 0),
                'source_column_id' => (int) ($rule['source_column_id'] ?? 0),
                'source_record_id' => (string) $item->source_record_id,
                'target_system_id' => (int) ($rule['target_system_id'] ?? 0),
                'target_column_id' => (int) ($rule['target_column_id'] ?? 0),
                'target_record_id' => $result['record_id'] ?? null,
                'outcome' => (string) ($result['outcome'] ?? FormsClient::RETRY),
            ]);
        }

        return true;
    }

    /** @param  array<string, mixed>  $rule */
    private function recordLink(DgJob $job, DgJobItem $item, array $rule, string $recordId, mixed $approval): void
    {
        try {
            DB::transaction(function () use ($job, $item, $rule, $recordId, $approval): void {
                DgLink::query()->create([
                    'link_key' => $item->link_key,
                    'rule_id' => (int) $rule['id'],
                    'job_id' => $job->id,
                    'item_id' => $item->id,
                    'src_system_id' => (int) $rule['source_system_id'],
                    'src_column_id' => (int) $rule['source_column_id'],
                    'src_record_id' => $item->source_record_id,
                    'src_row_no' => $item->source_row_no,
                    'src_row_hash' => $item->source_row_hash,
                    'src_row_occ' => (int) $item->source_row_occ,
                    'dst_system_id' => (int) $rule['target_system_id'],
                    'dst_column_id' => (int) $rule['target_column_id'],
                    'dst_definition_id' => (int) $rule['target_definition_id'],
                    'dst_record_id' => $recordId,
                    'status' => DgLink::STATUS_ACTIVE,
                    'created_by' => (int) $item->actor_user_id,
                ]);
                // 规则里「目标单据生成出来时」的回写：和关系在同一个事务里登记，关系在、登记就在
                WritebackRegistrar::generated($rule, $recordId);
                // 流程表单：单据建成了但启流失败（表单服务不抛错，只在结果里说）。单据已经在了，关系照记，把情况写明。
                $note = is_array($approval) && ($approval['ok'] ?? true) === false
                    ? '单据已生成，但审批流程没有启动（'.mb_substr((string) ($approval['error'] ?? $approval['reason'] ?? '原因不明'), 0, 120).'），请到目标表单里处理这一张'
                    : self::notesOf($item);
                $this->finishItem($item, DgJobItem::STATUS_DONE, $note, $recordId, $approval);
            });
        } catch (UniqueConstraintViolationException) {
            // 同一张单据的关系已经被另一个任务记下了：两边拿到的是同一条记录（防重复键相同）
            $link = DgLink::query()->where('link_key', $item->link_key)->first();
            $this->finishItem($item, DgJobItem::STATUS_DONE, self::notesOf($item), (string) ($link->dst_record_id ?? $recordId), $approval);
        }
    }

    /**
     * 并单建成了：这几条来源记录的占位转正（一条来源一条关系），登记「生成出来时」的回写；
     * 然后把只读的汇总数写到新单据上（建单时服务端不收只读字段的值，所以放在建成以后）。
     *
     * @param  array<string, mixed>  $rule
     * @param  array{sources: list<string>, late_values: array<string, mixed>}  $merge
     */
    private function recordMerge(DgJob $job, DgJobItem $item, array $rule, string $recordId, mixed $approval, array $merge): void
    {
        DB::transaction(function () use ($job, $item, $rule, $recordId, $approval): void {
            MergeLinks::settle((string) $item->link_key, $recordId, (int) $job->id, (int) $item->id);
            WritebackRegistrar::generated($rule, $recordId);
            $note = is_array($approval) && ($approval['ok'] ?? true) === false
                ? '单据已生成，但审批流程没有启动（'.mb_substr((string) ($approval['error'] ?? $approval['reason'] ?? '原因不明'), 0, 120).'），请到目标表单里处理这一张'
                : null;
            $this->finishItem($item, DgJobItem::STATUS_DONE, $note, $recordId, $approval);
        });
        $this->lateTotals($job, $rule, $recordId, $merge);
    }

    /**
     * 并单建成以后把只读的汇总数写上。没写成不算这一张没生成：留一条「按来源更新」的记录，worker 接着补。
     *
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $merge
     */
    private function lateTotals(DgJob $job, array $rule, string $recordId, array $merge): void
    {
        try {
            $this->follow->afterCreated($rule, $recordId, is_array($merge['late_values'] ?? null) ? $merge['late_values'] : []);
        } catch (Throwable $e) {
            Log::warning('docgen.merge.totals_failed', ['company_id' => $job->company_id, 'job_id' => $job->id, 'error' => $e->getMessage()]);
        }
    }

    /** 生成了草稿、但有必填项要人补的说明（Planner::memberDepts）；没有就是 null */
    public static function notesOf(DgJobItem $item): ?string
    {
        $notes = $item->payload['notes'] ?? null;

        return is_array($notes) && $notes !== [] ? implode('；', array_map('strval', $notes)) : null;
    }

    private function finishItem(DgJobItem $item, string $status, ?string $error, ?string $recordId = null, mixed $approval = null): void
    {
        if ($status === DgJobItem::STATUS_FAILED && is_array($item->payload['merge'] ?? null)) {
            // 并单没建成：把这几条来源记录的占位让出来（建没建成不确定的不让，等人确认）
            MergeLinks::release((string) $item->link_key);
        }
        $item->forceFill([
            'status' => $status,
            'error' => $error !== null ? mb_substr($error, 0, 480) : null,
            'target_record_id' => $recordId ?? $item->target_record_id,
            'approval' => is_array($approval) ? $approval : $item->approval,
        ])->save();
    }

    /** 按明细的结果给任务定状态。明细被人重试以后也会再调到这里。 */
    public function settle(DgJob $job): void
    {
        $counts = DgJobItem::query()->where('job_id', $job->id)
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $ok = (int) ($counts[DgJobItem::STATUS_DONE] ?? 0);
        $open = (int) ($counts[DgJobItem::STATUS_PENDING] ?? 0) + (int) ($counts[DgJobItem::STATUS_RUNNING] ?? 0);
        $bad = (int) ($counts[DgJobItem::STATUS_FAILED] ?? 0) + (int) ($counts[DgJobItem::STATUS_UNCERTAIN] ?? 0);
        if ($open > 0) {
            // 还有没做的（刚被人点了重试）：放回队列
            DgJob::query()->whereKey($job->id)->update([
                'status' => DgJob::STATUS_QUEUED, 'ok_count' => $ok, 'fail_count' => $bad, 'locked_at' => null, 'finished_at' => null,
            ]);
            TriggerRunner::jobSettled($job->refresh());

            return;
        }
        // 套餐：任务结束，整笔预留放掉（建成的已经逐张提交）
        $this->billing->jobFinished($job);
        DgJob::query()->whereKey($job->id)->update([
            'status' => $bad === 0 ? DgJob::STATUS_DONE : ($ok === 0 ? DgJob::STATUS_FAILED : DgJob::STATUS_PARTIAL),
            'ok_count' => $ok,
            'fail_count' => $bad,
            'locked_at' => null,
            'finished_at' => now(),
        ]);
        // jdy2-g7: 有没成的 / 生成了草稿，发站内信（发不出去不影响生成）
        DocgenNotifier::jobFinished($job->refresh());
        // 自动生成排出来的任务：把结果记回那条触发（规则列表的「最近的自动生成」看的是它）
        TriggerRunner::jobSettled($job->refresh());
    }
}
