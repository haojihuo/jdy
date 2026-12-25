<?php

namespace App\Http\Controllers;

use App\Docgen\Auto\Automation;
use App\Docgen\Auto\SubmitScanner;
use App\Docgen\Generate\Planner;
use App\Docgen\Platform\BuildGate;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgLink;
use App\Models\DgRule;
use App\Models\DgTrigger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 自动生成的记录：一条规则「最近的自动生成」，和没成的重试。只有企业管理员能看、能点。
 *
 * 自动生成没有人在场，没成的时候不会有人看到报错，所以每一次触发都留一行（dg_triggers），
 * 管理员在规则列表里看得到：哪张来源单据、流程是通过还是被拒绝、生成了没有、没生成是为什么。
 */
class TriggersController extends Controller
{
    public function __construct(private readonly CompanyClient $company, private readonly Planner $planner, private readonly BuildGate $gate) {}

    public function index(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return response()->json(['code' => 'DOCGEN_RULE_NOT_FOUND', 'message' => '规则不存在'], 404);
        }
        if ($deny = $this->denyUnlessDesigner($request, $rule)) {
            return $deny;
        }
        $limit = min(100, max(1, (int) $request->query('limit', 30)));
        $query = DgTrigger::query()->where('rule_id', $rule->id)->orderByDesc('id');
        if ($request->query('status') === 'failed') {
            $query->where('status', DgTrigger::STATUS_FAILED);
        }
        if (is_string($request->query('record_id')) && $request->query('record_id') !== '') {
            $query->where('source_record_id', $request->query('record_id'));
        }
        if ((int) $request->query('before_id', 0) > 0) {
            $query->where('id', '<', (int) $request->query('before_id'));
        }
        $triggers = $query->limit($limit)->get();

        // 这些来源单据按这条规则现在有哪些生成出来的单据（看关系，不看是哪一次任务建的）
        $made = [];
        $recordIds = $triggers->pluck('source_record_id')->unique()->values()->all();
        if ($recordIds !== []) {
            DgLink::query()->where('rule_id', $rule->id)->whereIn('src_record_id', $recordIds)
                ->where('status', DgLink::STATUS_ACTIVE)->orderBy('id')
                ->get(['src_record_id', 'dst_record_id'])
                ->each(function (DgLink $link) use (&$made): void {
                    $made[(string) $link->src_record_id][] = (string) $link->dst_record_id;
                });
        }
        // 排出来的任务里有没有「结果不确定」的
        $uncertain = [];
        $jobIds = $triggers->pluck('job_id')->filter()->unique()->values()->all();
        if ($jobIds !== []) {
            $uncertain = DgJobItem::query()->whereIn('job_id', $jobIds)->where('status', DgJobItem::STATUS_UNCERTAIN)
                ->selectRaw('job_id, COUNT(*) AS n')->groupBy('job_id')->pluck('n', 'job_id')->all();
        }

        return response()->json([
            'rule' => [
                'id' => (int) $rule->id,
                'name' => (string) $rule->name,
                'source_system_id' => (int) $rule->source_system_id,
                'source_column_id' => (int) $rule->source_column_id,
                'source_definition_id' => (int) $rule->source_definition_id,
                'target_system_id' => (int) $rule->target_system_id,
                'target_column_id' => (int) $rule->target_column_id,
                'target_definition_id' => (int) $rule->target_definition_id,
            ],
            'failed_count' => DgTrigger::query()->where('rule_id', $rule->id)->where('status', DgTrigger::STATUS_FAILED)->count(),
            'next_before_id' => $triggers->count() === $limit ? (int) $triggers->last()->id : null,
            'items' => $triggers->map(static fn (DgTrigger $t): array => [
                'id' => (int) $t->id,
                'status' => (string) $t->status,
                'flow_status' => (string) $t->flow_status,
                'kind' => (string) ($t->kind ?? DgTrigger::KIND_FLOW),
                'source' => $t->source,
                'stage' => (string) ($t->stage ?? DgTrigger::STAGE_GENERATE),
                'notify' => $t->notify_status === null ? null : ['status' => $t->notify_status, 'count' => (int) $t->notify_count, 'note' => (string) ($t->notify_note ?? '')],
                'record_id' => (string) $t->source_record_id,
                'record_title' => (string) ($t->record_title ?? ''),
                'reason' => $t->reason,
                'reason_code' => $t->reason_code,   // 被哪一道上限拦下来的，见接口文档；别的原因是 null
                'ended_at' => $t->ended_at?->format('Y-m-d H:i:s'),
                'updated_at' => $t->updated_at?->format('Y-m-d H:i:s'),
                'job_id' => $t->job_id,
                // 这张来源单据按这条规则生成出来的单据
                'targets' => $made[(string) $t->source_record_id] ?? [],
                'can_retry' => $t->status === DgTrigger::STATUS_FAILED,
                // 有「结果不确定」的单据：重试前要人先确认它们没有建出来
                'needs_confirm' => $t->status === DgTrigger::STATUS_FAILED && $t->job_id !== null && ($uncertain[$t->job_id] ?? 0) > 0,
            ])->values(),
        ]);
    }

    /**
     * 重试一条没成的自动生成：重新看一遍来源单据（按规则现在的样子），该生成的重新排。
     * 已经生成成功的那几张不会再生成（关系还在）。
     * 上一次有「结果不确定」的单据（建单请求中途断了，建没建成不知道）时，要先确认目标表单里没有它们，
     * 确认以后换一轮防重复键重做；万一其实建成了会多出一张，所以必须人确认。
     */
    public function retry(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $trigger = DgTrigger::query()->find($id);
        if ($trigger === null) {
            return response()->json(['code' => 'DOCGEN_TRIGGER_NOT_FOUND', 'message' => '这条记录不存在'], 404);
        }
        // XL：重试是改动，规则牵涉的系统都要在搭建范围里
        $owner = DgRule::withTrashed()->find($trigger->rule_id);
        if ($deny = $this->gate->deny($request, $owner === null ? [PHP_INT_MAX] : BuildGate::ofRule($owner), '重试自动生成')) {
            return $deny;
        }
        // 审批触发的也一样：看、重试都要有来源表单的设计权限
        if ($owner !== null && ($deny = $this->denyUnlessDesigner($request, $owner))) {
            return $deny;
        }
        if ($trigger->kind === DgTrigger::KIND_SUBMITTED) {
            $rule = DgRule::query()->find($trigger->rule_id);
            if ($rule === null) {
                return response()->json(['code' => 'DOCGEN_RULE_NOT_FOUND', 'message' => '规则已经删除，不能重试'], 404);
            }
            if (! Automation::enabledFor((int) $trigger->company_id)) {
                return AutomationController::off();
            }
            if ($trigger->status === DgTrigger::STATUS_FAILED && SubmitScanner::waiting() >= (int) config('docgen.submit_queue_max')) {
                return response()->json(['code' => 'DOCGEN_QUEUE_FULL', 'message' => '排队等着执行的自动化还很多，等前面的做完以后再重试'], 409);
            }
        }
        if ($trigger->status !== DgTrigger::STATUS_FAILED) {
            return response()->json(['code' => 'DOCGEN_NOT_RETRYABLE', 'message' => '这一条不需要重试'], 409);
        }
        $job = $trigger->job_id !== null ? DgJob::query()->find($trigger->job_id) : null;
        if ($job !== null && ! $job->isFinished()) {
            return response()->json(['code' => 'DOCGEN_JOB_RUNNING', 'message' => '上一次的生成还在进行，等它结束以后再重试'], 409);
        }
        $uncertain = $job === null ? collect() : DgJobItem::query()->where('job_id', $job->id)
            ->where('status', DgJobItem::STATUS_UNCERTAIN)->get();
        if ($uncertain->isNotEmpty() && $request->boolean('confirm_not_created') !== true) {
            return response()->json([
                'code' => 'DOCGEN_CONFIRM_REQUIRED',
                'message' => '有 '.$uncertain->count().' 张单据上一次生成中途中断，是否已经建出来不确定。请先到目标表单里确认它们没有生成，再重试',
            ], 422);
        }

        if ($request->boolean('confirm_row_changed') !== true && ($changed = $this->rowChanged($trigger)) !== null) {
            return ($changed['unavailable'] ?? false)
                ? response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => $changed['message']], 503)
                : response()->json(['code' => 'DOCGEN_ROW_CHANGED'] + $changed, 422);
        }

        if (! $this->requeue($trigger, $uncertain)) {
            return response()->json(['code' => 'DOCGEN_NOT_RETRYABLE', 'message' => '这一条刚被别人重试过'], 409);
        }

        return response()->json(['ok' => true, 'trigger' => ['id' => (int) $trigger->id, 'status' => (string) $trigger->status]]);
    }

    /**
     * 「全部重试」：一条规则没成的，从最早的开始放回去排队。一次最多 retry_all_max 条，排队的位置不够就先放得下的那些；没轮到的再点一次。
     * 要人先看一眼的（建没建成不确定、生成过又改了内容、上一次还没结束）跳过，告诉他有几条，请他逐条处理。
     * 不会重复生成：已经生成过的有关系记着，同时点两次也只有一次改得到状态。
     */
    public function retryAll(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return response()->json(['code' => 'DOCGEN_RULE_NOT_FOUND', 'message' => '规则不存在'], 404);
        }
        if ($deny = $this->denyUnlessDesigner($request, $rule) ?? $this->gate->deny($request, BuildGate::ofRule($rule), '重试自动生成')) {
            return $deny;
        }
        if ($rule->status !== DgRule::STATUS_ENABLED) {
            return response()->json(['code' => 'DOCGEN_RULE_OFF', 'message' => '这条规则没有启用，重试也不会执行；请先启用'], 409);
        }
        $room = (int) config('docgen.retry_all_max');
        if (RuleConfig::onSubmit($rule->config)) {
            if (! Automation::enabledFor((int) $rule->company_id)) {
                return AutomationController::off();
            }
            $room = min($room, (int) config('docgen.submit_queue_max') - SubmitScanner::waiting());
            if ($room <= 0) {
                return response()->json(['code' => 'DOCGEN_QUEUE_FULL', 'message' => '排队等着执行的自动化还很多，等前面的做完以后再重试'], 409);
            }
        }
        $until = microtime(true) + (int) config('docgen.retry_all_seconds');
        $retried = 0;
        $skipped = ['uncertain' => 0, 'row_changed' => 0, 'running' => 0, 'unavailable' => 0];
        $after = 0;
        while ($retried < $room && microtime(true) < $until) {
            $rows = DgTrigger::query()->where('rule_id', $rule->id)->where('status', DgTrigger::STATUS_FAILED)->where('id', '>', $after)->orderBy('id')->limit(50)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $jobIds = $rows->pluck('job_id')->filter()->unique()->values()->all();
            $open = DgJob::query()->whereIn('id', $jobIds)->whereIn('status', [DgJob::STATUS_QUEUED, DgJob::STATUS_RUNNING])->pluck('id')->flip();
            $unsure = DgJobItem::query()->whereIn('job_id', $jobIds)->where('status', DgJobItem::STATUS_UNCERTAIN)->pluck('job_id')->flip();
            foreach ($rows as $trigger) {
                if ($retried >= $room || microtime(true) >= $until) {
                    break;
                }
                $after = (int) $trigger->id;
                $why = match (true) {
                    $trigger->job_id !== null && $open->has($trigger->job_id) => 'running',
                    $trigger->job_id !== null && $unsure->has($trigger->job_id) => 'uncertain',
                    ($changed = $this->rowChanged($trigger)) !== null => $changed['unavailable'] ?? false ? 'unavailable' : 'row_changed',
                    default => null,
                };
                if ($why !== null) {
                    $skipped[$why]++;
                } elseif ($this->requeue($trigger, collect())) {
                    $retried++;
                }
            }
        }
        $left = DgTrigger::query()->where('rule_id', $rule->id)->where('status', DgTrigger::STATUS_FAILED)->count();
        $manual = $skipped['uncertain'] + $skipped['row_changed'];
        $more = max(0, $left - array_sum($skipped));
        $message = $retried > 0 ? "已经放回去重新执行 {$retried} 条" : '没有可以一起重试的';
        $message .= $manual > 0 ? "；有 {$manual} 条要逐条确认后再重试（上次建没建成不确定，或者生成过又改了内容）" : '';
        $message .= $more > 0 ? "；还有 {$more} 条没轮到，等这一批做完再点一次" : '';

        return response()->json(['ok' => true, 'retried' => $retried, 'skipped' => $skipped, 'remaining' => $left, 'more' => $more, 'message' => $message]);
    }

    /**
     * 按行生成的：有几行已经生成过单据、后来又改了内容。改过的行会被当成新的一行，重试会照新内容多生成一张，要先让人知道。
     * 不会多生成的（没生成过、改的不是生成过的行、这次本来也不会生成）返回 null。
     *
     * @return array{message: string, changed_count?: int, new_count?: int, unavailable?: bool}|null
     */
    private function rowChanged(DgTrigger $trigger): ?array
    {
        if ($trigger->stage === DgTrigger::STAGE_NOTIFY || ! DgLink::query()->where('rule_id', $trigger->rule_id)->where('src_record_id', $trigger->source_record_id)
            ->where('status', DgLink::STATUS_ACTIVE)->where('src_row_hash', '!=', '-')->exists()) {
            return null;
        }
        $rule = DgRule::query()->find($trigger->rule_id);
        if ($rule === null) {
            return null;
        }
        $plan = $this->planner->planAuto($rule, (string) $trigger->source_record_id, (int) $trigger->finisher_id ?: null);
        if ($plan['outcome'] === Planner::LATER) {
            return ['message' => '暂时读不到这张来源单据，没有重试，请稍后再试', 'unavailable' => true];
        }
        if ($plan['outcome'] !== Planner::GO || $plan['changed'] <= 0) {
            return null;
        }
        $new = count($plan['items']);

        return [
            'message' => "这张单里有 {$plan['changed']} 行已经生成过单据，后来又改了内容（或被删掉）。现在重试会照新内容再生成 {$new} 张，原来生成的那 {$plan['changed']} 张还在，可能会重复。确认要继续吗？",
            'changed_count' => $plan['changed'], 'new_count' => $new,
        ];
    }

    /**
     * 放回去排队。只有还是「没成」的才改得到；两个人同时点，只有一个成。
     *
     * @param  \Illuminate\Support\Collection<int, DgJobItem>  $uncertain  人确认过没建出来的
     */
    private function requeue(DgTrigger $trigger, \Illuminate\Support\Collection $uncertain): bool
    {
        return DB::transaction(function () use ($trigger, $uncertain): bool {
            $fresh = DgTrigger::query()->whereKey($trigger->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->status !== DgTrigger::STATUS_FAILED) {
                return false;
            }
            foreach ($uncertain as $item) {
                // 人确认过没建出来：这一张下次用新的一轮防重复键（attempt 加一，新任务会接着这个数）
                $item->forceFill([
                    'status' => DgJobItem::STATUS_FAILED,
                    'attempt' => (int) $item->attempt + 1,
                    'error' => '已确认没有生成，重新生成',
                ])->save();
            }
            $trigger->forceFill([
                'status' => DgTrigger::STATUS_PENDING,
                'retry_no' => (int) $trigger->retry_no + 1,
                'tries' => 0,
                'reason' => null,
                'reason_code' => null,
                'locked_at' => null,
            ])->save();

            return true;
        });
    }

    private function denyUnlessDesigner(Request $request, DgRule $rule): ?JsonResponse
    {
        return $this->company->canDesign((int) $request->attributes->get('user_id'), (int) $rule->source_system_id, (int) $rule->source_column_id)
            ? null : AutomationController::noDesign();
    }

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        return $request->attributes->get('is_admin') === true
            ? null
            : response()->json(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以查看自动生成的记录'], 403);
    }
}
