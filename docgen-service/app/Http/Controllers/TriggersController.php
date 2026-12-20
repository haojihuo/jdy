<?php

namespace App\Http\Controllers;

use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgLink;
use App\Models\DgRule;
use App\Models\DgTrigger;
use App\Docgen\Platform\BuildGate;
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
    public function __construct(private readonly BuildGate $gate) {}

    public function index(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return response()->json(['code' => 'DOCGEN_RULE_NOT_FOUND', 'message' => '规则不存在'], 404);
        }
        $limit = min(100, max(1, (int) $request->query('limit', 30)));
        $query = DgTrigger::query()->where('rule_id', $rule->id)->orderByDesc('id');
        if ($request->query('status') === 'failed') {
            $query->where('status', DgTrigger::STATUS_FAILED);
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
            'items' => $triggers->map(static fn (DgTrigger $t): array => [
                'id' => (int) $t->id,
                'status' => (string) $t->status,
                'flow_status' => (string) $t->flow_status,
                'record_id' => (string) $t->source_record_id,
                'record_title' => (string) ($t->record_title ?? ''),
                'reason' => $t->reason,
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
        // XL：重试是改动，和改规则同一个口径（维护权限 + 牵涉的系统都在搭建范围里）
        $rule = DgRule::withTrashed()->find($trigger->rule_id);
        if ($deny = $this->gate->deny($request, $rule === null ? [PHP_INT_MAX] : BuildGate::ofRule($rule), '重试自动生成')) {
            return $deny;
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

        DB::transaction(function () use ($trigger, $uncertain): void {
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
                'locked_at' => null,
            ])->save();
        });

        return response()->json(['ok' => true, 'trigger' => ['id' => (int) $trigger->id, 'status' => (string) $trigger->status]]);
    }

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        return $request->attributes->get('is_admin') === true
            ? null
            : response()->json(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以查看自动生成的记录'], 403);
    }
}
