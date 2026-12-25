<?php

namespace App\Http\Controllers;

use App\Docgen\Platform\BuildGate;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\TableGate;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgRule;
use App\Models\DgWriteback;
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
    public function __construct(private readonly CompanyClient $company, private readonly BuildGate $gate, private readonly TableGate $tables) {}

    public function index(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);
        $see = $this->tables->see($request, TableGate::ofRule($rule));
        if ($see === TableGate::DOWN) {
            return TableGate::unavailable();
        }
        if ($rule === null || $see === TableGate::NONE) {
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
            'items' => $query->limit($limit)->get()->map(fn (DgWriteback $w): array => $this->shown($request, $rule, $w) + [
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
                'written' => array_map(static fn ($x) => is_array($x) ? array_diff_key($x, ['at' => 0]) : $x, is_array($w->result) ? $w->result : []),
                'can_retry' => $w->status === DgWriteback::STATUS_FAILED,
                'hidden' => false,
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
        $rule = $writeback === null ? null : DgRule::withTrashed()->find($writeback->rule_id);
        $see = $writeback === null ? TableGate::NONE : $this->seeRow($request, $rule, $writeback);
        if ($see === TableGate::DOWN) {
            return TableGate::unavailable();
        }
        // 牵涉到的表有一张没有设计权限，就当没有这一条（不说有没有）
        if ($writeback === null || $see !== TableGate::ALL || ($rule === null && $request->attributes->get('level') !== 'super_admin')) {
            return response()->json(['code' => 'DOCGEN_WRITEBACK_NOT_FOUND', 'message' => '这条记录不存在'], 404);
        }
        // XL：重试是改动，规则牵涉的系统都要在搭建范围里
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

    /**
     * 有一张表他没有设计权限（或者一时核对不了）：只留「有这么一条、成没成、什么时候」，内容隐去，也不给重试。
     *
     * @return array<string, mixed>
     */
    private function shown(Request $request, DgRule $rule, DgWriteback $w): array
    {
        return $this->seeRow($request, $rule, $w) === TableGate::ALL ? [] : [
            'reason' => TableGate::HIDDEN, 'record_id' => '', 'record_title' => '', 'written' => [], 'can_retry' => false, 'hidden' => true,
        ];
    }

    /**
     * 这一条牵涉的表：触发它的单据、规则现在的来源目标和回写对象，加上当时真的写进去的那几张（result 里的 at）。
     * 以前的记录没存 at：这条记录建出来以后规则动过的话，说不清当时写的是哪张表，按没有权限算（超级管理员照常）。
     * 和 created_at 比，不和 updated_at 比：重试、排队再试都会改 updated_at，一改旧内容又露出来。
     */
    private function seeRow(Request $request, ?DgRule $rule, DgWriteback $w): string
    {
        $tables = [[(int) $w->dst_system_id, (int) $w->dst_column_id], ...TableGate::ofRule($rule)];
        foreach (is_array($w->result) ? $w->result : [] as $one) {
            $at = is_array($one) ? ($one['at'] ?? null) : null;
            if (is_array($at)) {
                $tables[] = [(int) ($at[0] ?? 0), (int) ($at[1] ?? 0)];
            } elseif ($rule === null || $rule->updated_at === null || $w->created_at === null || $rule->updated_at->gte($w->created_at)) {
                $tables[] = [0, 0];   // 说不清是哪张：谁都不算有权限
            }
        }

        return $this->tables->see($request, $tables);
    }

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        return $request->attributes->get('is_admin') === true
            ? null
            : response()->json(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以查看回写的记录'], 403);
    }
}
