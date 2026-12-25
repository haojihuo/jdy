<?php

namespace App\Http\Controllers;

use App\Docgen\Generate\JobRunner;
use App\Docgen\Generate\JobStarter;
use App\Docgen\Generate\Planner;
use App\Docgen\Merge\MergeLinks;
use App\Docgen\Platform\TableGate;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 手工生成：预览 → 开始生成 → 看进度 → 失败的重试。
 *
 * 预览和开始生成都要求操作人看得到来源记录（数据权限由 forms-service 按他的范围过滤）。
 * 开始生成时浏览器只传「预览凭证 + 选了哪几张」，要写进目标单据的值由服务端重新从来源记录算。
 */
class GenerateController extends Controller
{
    public function __construct(
        private readonly Planner $planner,
        private readonly JobStarter $starter,
        private readonly JobRunner $runner,
        private readonly TableGate $tables,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rule_id' => ['required', 'integer', 'min:1'],
            'record_ids' => ['required', 'array', 'min:1', 'max:'.(int) config('docgen.max_source_records')],
            'record_ids.*' => ['string', 'size:24'],
        ]);
        $userId = (int) $request->attributes->get('user_id');
        $rule = DgRule::query()->find((int) $data['rule_id']);
        if ($rule === null) {
            return $this->ruleGone();
        }
        $plan = $this->planner->plan($rule, array_values($data['record_ids']), $userId);
        if (! $plan['ok']) {
            return response()->json(['code' => 'DOCGEN_PREVIEW_FAILED', 'message' => $plan['message']], $plan['status']);
        }

        // 「开始生成」的凭证：记着是谁、哪条规则、哪些记录。只认本人、本企业。
        $token = Str::random(48);
        Cache::put($this->tokenKey($request, $token), [
            'rule_id' => (int) $rule->id,
            'record_ids' => array_values(array_unique($data['record_ids'])),
        ], (int) config('docgen.run_token_ttl'));

        $maxItems = (int) ($rule->config['max_items'] ?? config('docgen.max_items_default'));
        $new = count(array_filter($plan['items'], static fn (array $i): bool => $i['status'] === Planner::NEW));

        return response()->json([
            'run_token' => $token,
            'rule' => [
                'id' => (int) $rule->id, 'name' => (string) $rule->name,
                'split_mode' => (string) $rule->split_mode, 'max_items' => $maxItems,
                'submit_mode' => (string) ($rule->config['submit_mode'] ?? 'submit'),
            ],
            'records' => $plan['records'],
            'items' => array_map([$this, 'presentPlanItem'], $plan['items']),
            'new_count' => $new,
        ]);
    }

    public function run(Request $request): JsonResponse
    {
        $data = $request->validate([
            'run_token' => ['required', 'string', 'size:48', 'alpha_num'],
            'keys' => ['required', 'array', 'min:1', 'max:'.(int) config('docgen.max_items_limit')],
            'keys.*' => ['string', 'max:64'],
        ]);
        $userId = (int) $request->attributes->get('user_id');

        // 同一次点击重发（双击、网络重试）：直接回上次那个任务
        $existing = DgJob::query()->where('run_token', $data['run_token'])->first();
        if ($existing !== null) {
            return $existing->triggered_by === $userId
                ? response()->json(['job' => $this->presentJob($existing, false), 'created' => false])
                : $this->expired();
        }

        $ticket = Cache::get($this->tokenKey($request, $data['run_token']));
        if (! is_array($ticket)) {
            return $this->expired();
        }
        $rule = DgRule::query()->find((int) $ticket['rule_id']);
        if ($rule === null) {
            return $this->ruleGone();
        }
        $plan = $this->planner->plan($rule, $ticket['record_ids'], $userId);
        if (! $plan['ok']) {
            return response()->json(['code' => 'DOCGEN_RUN_FAILED', 'message' => $plan['message']], $plan['status']);
        }

        $keys = array_values(array_unique($data['keys']));
        $byKey = [];
        foreach ($plan['items'] as $item) {
            $byKey[$item['key']] = $item;
        }
        $selected = [];
        foreach ($keys as $key) {
            // 选中的那张现在不是「可以生成」了（来源改了、别人已经生成了）：整个不做，让他重新看一眼
            if (! isset($byKey[$key]) || $byKey[$key]['status'] !== Planner::NEW) {
                return response()->json(['code' => 'DOCGEN_PLAN_CHANGED', 'message' => '来源单据或生成情况在预览之后有变化，请重新预览'], 409);
            }
            $selected[] = $byKey[$key];
        }
        $maxItems = (int) ($rule->config['max_items'] ?? config('docgen.max_items_default'));
        if (count($selected) > $maxItems) {
            return response()->json(['code' => 'DOCGEN_TOO_MANY_ITEMS', 'message' => "这条规则一次最多生成 {$maxItems} 张，请分几次生成"], 422);
        }

        $started = $this->starter->start($rule, $selected, $data['run_token'], $userId);
        if ($started['job'] === null) {
            return response()->json(['code' => 'DOCGEN_PLAN_CHANGED', 'message' => $started['message']], 409);
        }

        return response()->json(['job' => $this->presentJob($started['job'], false), 'created' => $started['created']], $started['created'] ? 201 : 200);
    }

    public function job(Request $request, int $id): JsonResponse
    {
        $job = DgJob::query()->find($id);
        $see = $this->seeJob($request, $job);
        if ($see === TableGate::DOWN) {
            return TableGate::unavailable();
        }

        return $job === null || $see === TableGate::NONE
            ? response()->json(['code' => 'DOCGEN_JOB_NOT_FOUND', 'message' => '任务不存在'], 404)
            : response()->json(['job' => $this->presentJob($job, true, $see !== TableGate::ALL)]);
    }

    /**
     * 重试一张没成的：
     *   failed    → 原样再排一次（防重复键不变，上回其实建成了的话拿回的是那一条）；
     *   uncertain → 上回中途中断、建没建成不知道。要操作人确认「目标表单里没有这张」才重做，
     *               重做用新的一轮防重复键；万一上回其实建成了，会多出一张，所以必须人确认。
     */
    public function retry(Request $request, int $id, int $itemId): JsonResponse
    {
        $job = DgJob::query()->find($id);
        $see = $this->seeJob($request, $job);
        if ($see === TableGate::DOWN) {
            return TableGate::unavailable();
        }
        $item = $job === null || $see !== TableGate::ALL ? null : DgJobItem::query()->where('job_id', $job->id)->find($itemId);
        if ($job === null || $item === null) {
            return response()->json(['code' => 'DOCGEN_JOB_NOT_FOUND', 'message' => '任务不存在'], 404);
        }
        if (! $job->isFinished()) {
            return response()->json(['code' => 'DOCGEN_JOB_RUNNING', 'message' => '任务还在进行，等它结束以后再重试'], 409);
        }
        if ($item->status === DgJobItem::STATUS_UNCERTAIN) {
            if ($request->boolean('confirm_not_created') !== true) {
                return response()->json(['code' => 'DOCGEN_CONFIRM_REQUIRED', 'message' => '请先到目标表单里确认这张单据没有生成，再重试'], 422);
            }
            $item->forceFill(['attempt' => (int) $item->attempt + 1]);
        } elseif ($item->status !== DgJobItem::STATUS_FAILED) {
            return response()->json(['code' => 'DOCGEN_NOT_RETRYABLE', 'message' => '这一张不需要重试'], 409);
        }
        $merge = is_array($item->payload['merge'] ?? null) ? $item->payload['merge'] : null;
        if ($merge !== null && ! MergeLinks::reserved((string) $item->link_key)) {
            // 并单没建成时占位已经让出去了：重试要重新占（这期间别人可能已经把其中哪一条并走了）
            $refused = DB::transaction(function () use ($job, $item, $merge): ?string {
                $rule = DgRule::query()->whereKey($job->rule_id)->lockForUpdate()->first();
                if ($rule === null || $rule->status !== DgRule::STATUS_ENABLED) {
                    return '这条生成规则没有启用';
                }
                $sources = array_values(array_filter(is_array($merge['sources'] ?? null) ? $merge['sources'] : [], 'is_string'));
                $conflict = MergeLinks::conflict((int) $rule->id, (string) $item->link_key, $sources, (bool) (RuleConfig::merge($rule->config)['repeat'] ?? false));
                if ($conflict !== null) {
                    return $conflict.'，请重新预览后再生成';
                }
                MergeLinks::reserve($job->rule_snapshot, (string) $item->link_key, $sources, (int) $job->id, (int) $item->id, (int) $item->actor_user_id);

                return null;
            });
            if ($refused !== null) {
                return response()->json(['code' => 'DOCGEN_PLAN_CHANGED', 'message' => $refused], 409);
            }
        }
        $item->forceFill(['status' => DgJobItem::STATUS_PENDING, 'tries' => 0, 'error' => null])->save();
        $this->runner->settle($job);

        return response()->json(['job' => $this->presentJob($job->refresh(), true)]);
    }

    /** 发起人看自己的任务照常；别人的（含自动生成的）只有管理员能看，而且来源、目标两张表都要有设计权限 */
    private function seeJob(Request $request, ?DgJob $job): string
    {
        return match (true) {
            $job === null => TableGate::NONE,
            (int) $job->triggered_by > 0 && (int) $job->triggered_by === (int) $request->attributes->get('user_id') => TableGate::ALL,
            default => $this->tables->see($request, array_slice(TableGate::ofRule($job->rule_snapshot ?? []), 0, 2)),
        };
    }

    /** @return array<string, mixed> */
    private function presentPlanItem(array $item): array
    {
        // values（要写进目标单据的值）和 actor 不给浏览器：开始生成时服务端自己重算
        return [
            'key' => $item['key'],
            'record_id' => $item['record_id'],
            'record_title' => $item['record_title'] ?? '',
            'row_no' => $item['row_no'],
            'status' => $item['status'],
            'problems' => $item['problems'],
            'summary' => $item['summary'],
        ] + (isset($item['merge']) ? [
            // 并单：这一张里有哪几条来源记录、每条占的那一行长什么样、主表的汇总数
            'merge' => [
                'subform' => $item['merge']['subform'],
                'count' => count($item['merge']['sources']),
                'rows' => $item['merge']['rows'],
                'totals' => $item['merge']['totals'],
            ],
        ] : []);
    }

    /** @return array<string, mixed> */
    private function presentJob(DgJob $job, bool $withItems, bool $hide = false): array
    {
        $out = [
            'id' => (int) $job->id,
            'rule_id' => (int) $job->rule_id,
            'rule_name' => (string) ($job->rule_snapshot['name'] ?? ''),
            'status' => (string) $job->status,
            'total' => (int) $job->total,
            'ok_count' => (int) $job->ok_count,
            'fail_count' => (int) $job->fail_count,
            'target_system_id' => (int) ($job->rule_snapshot['target_system_id'] ?? 0),
            'target_column_id' => (int) ($job->rule_snapshot['target_column_id'] ?? 0),
            'target_definition_id' => (int) ($job->rule_snapshot['target_definition_id'] ?? 0),
            'created_at' => $job->created_at?->format('Y-m-d H:i:s'),
            'finished_at' => $job->finished_at?->format('Y-m-d H:i:s'),
            'hidden' => $hide,
        ];
        if ($withItems) {
            $items = DgJobItem::query()->where('job_id', $job->id)->orderBy('seq')->get();
            $out['done_count'] = $items->where('status', DgJobItem::STATUS_DONE)->count();
            $out['items'] = $items->map(static fn (DgJobItem $i): array => ($hide ? [
                'record_id' => '', 'record_title' => '', 'row_no' => null, 'error' => $i->error === null ? null : TableGate::HIDDEN, 'target_record_id' => null, 'summary' => [],
            ] : []) + [
                'id' => (int) $i->id,
                'seq' => (int) $i->seq,
                'record_id' => (string) $i->source_record_id,
                'record_title' => (string) ($i->payload['record_title'] ?? ''),
                'row_no' => $i->source_row_no,
                'status' => (string) $i->status,
                'error' => $i->error,
                'target_record_id' => $i->target_record_id,
                'summary' => $i->payload['summary'] ?? [],
            ])->values();
        }

        return $out;
    }

    private function tokenKey(Request $request, string $token): string
    {
        return 'docgen:run:'.(int) $request->attributes->get('company_id').':'.(int) $request->attributes->get('user_id').':'.$token;
    }

    private function expired(): JsonResponse
    {
        return response()->json(['code' => 'DOCGEN_TOKEN_EXPIRED', 'message' => '预览已过期，请重新预览'], 409);
    }

    private function ruleGone(): JsonResponse
    {
        return response()->json(['code' => 'DOCGEN_RULE_NOT_FOUND', 'message' => '生成规则不存在或已删除'], 404);
    }
}
