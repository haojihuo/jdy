<?php

namespace App\Http\Controllers;

use App\Docgen\Platform\CompanyClient;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgRule;
use App\Models\DgWriteback;
use App\Docgen\Platform\BuildGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 回写的记录：一条规则「最近的回写」，和没成的重试。只有企业管理员能看、能点。
 *
 * 回写没有人在场，没成的时候不会有人看到报错，所以每一次都留一行（dg_writebacks），
 * 管理员在规则列表里看得到：哪张单据触发的、是生成出来还是流程通过 / 被拒绝、写了哪几张上游单据的什么、没写是为什么。
 */
class WritebacksController extends Controller
{
    public function __construct(private readonly CompanyClient $company, private readonly BuildGate $gate) {}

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
        $query = DgWriteback::query()->where('rule_id', $rule->id)->orderByDesc('id');
        if ($request->query('status') === 'failed') {
            $query->where('status', DgWriteback::STATUS_FAILED);
        }

        // 规则里现在配的回写：写到哪个栏目（名称只在这个管理员本来就看得到那个栏目时给）
        $userId = (int) $request->attributes->get('user_id');
        $names = [];
        $entries = [];
        foreach (RuleConfig::writebacks($rule->config) as $w) {
            $system = $w['to']['kind'] === 'ancestor' ? (int) $w['to']['system_id'] : (int) $rule->source_system_id;
            $column = $w['to']['kind'] === 'ancestor' ? (int) $w['to']['column_id'] : (int) $rule->source_column_id;
            $names[$system] ??= $this->company->visibleColumns($userId, $system);
            $entries[] = [
                'key' => $w['key'],
                'on' => $w['on'],
                'to' => $w['to']['kind'],
                'reach' => $w['to']['reach'] ?? null,
                'to_system_id' => $system,
                'to_column_id' => $column,
                'to_name' => $names[$system][$column]['name'] ?? '',
                'fields' => count($w['sets']),
            ];
        }

        return response()->json([
            'rule' => [
                'id' => (int) $rule->id,
                'name' => (string) $rule->name,
                'target_system_id' => (int) $rule->target_system_id,
                'target_column_id' => (int) $rule->target_column_id,
                'target_definition_id' => (int) $rule->target_definition_id,
            ],
            'writebacks' => $entries,
            'failed_count' => DgWriteback::query()->where('rule_id', $rule->id)->where('status', DgWriteback::STATUS_FAILED)->count(),
            'items' => $query->limit($limit)->get()->map(static fn (DgWriteback $w): array => [
                'id' => (int) $w->id,
                'key' => (string) $w->wb_key,
                'event' => (string) $w->event,
                'status' => (string) $w->status,
                'reason' => $w->reason,
                // 触发这次回写的目标单据
                'record_id' => (string) $w->dst_record_id,
                'record_title' => (string) ($w->record_title ?? ''),
                'event_at' => $w->event_at?->format('Y-m-d H:i:s'),
                'updated_at' => $w->updated_at?->format('Y-m-d H:i:s'),
                // 写了哪几张上游单据：[{record_id, set: {字段 code: 值}, changed: [真的改了的字段], note?}]
                'written' => is_array($w->result) ? $w->result : [],
                'can_retry' => $w->status === DgWriteback::STATUS_FAILED,
            ])->values(),
        ]);
    }

    /**
     * 重试一条没成的回写：按规则现在的样子重新做一遍（读目标单据、找上游单据、算值、写）。
     * 重做是安全的：写的是「把这个字段设成这个值」；这期间有更新的事件已经写过的字段不会被这一条盖回去。
     */
    public function retry(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $writeback = DgWriteback::query()->find($id);
        if ($writeback === null) {
            return response()->json(['code' => 'DOCGEN_WRITEBACK_NOT_FOUND', 'message' => '这条记录不存在'], 404);
        }
        // XL：重试是改动，和改规则同一个口径（维护权限 + 牵涉的系统都在搭建范围里）
        $rule = DgRule::withTrashed()->find($writeback->rule_id);
        if ($deny = $this->gate->deny($request, $rule === null ? [PHP_INT_MAX] : BuildGate::ofRule($rule), '重试回写')) {
            return $deny;
        }
        if ($writeback->status !== DgWriteback::STATUS_FAILED) {
            return response()->json(['code' => 'DOCGEN_NOT_RETRYABLE', 'message' => '这一条不需要重试'], 409);
        }
        $writeback->forceFill([
            'status' => DgWriteback::STATUS_PENDING,
            'tries' => 0,
            'reason' => null,
            'locked_at' => null,
        ])->save();

        return response()->json(['ok' => true, 'writeback' => ['id' => (int) $writeback->id, 'status' => (string) $writeback->status]]);
    }

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        return $request->attributes->get('is_admin') === true
            ? null
            : response()->json(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以查看回写的记录'], 403);
    }
}
