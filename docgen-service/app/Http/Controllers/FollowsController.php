<?php

namespace App\Http\Controllers;

use App\Docgen\Merge\FollowRunner;
use App\Docgen\Platform\BuildGate;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Platform\TableGate;
use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgFollow;
use App\Models\DgLink;
use App\Models\DgRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 跟随来源（并单出来的单据按来源单据更新）：
 *   - 规则的「跟随更新」记录和没成的重试：只有企业管理员能看、能点；
 *   - 手工「按来源更新」：在目标单据的「关联单据」里点。要这个人看得到、也改得了这张单据
 *     （平台的数据权限说了算），停止条件成立（比如已封账）就不给点。
 *
 * 跟随更新没有人在场，没成的时候不会有人看到报错，所以每一次都留一行（dg_follows）。
 */
class FollowsController extends Controller
{
    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly FollowRunner $runner,
        private readonly BuildGate $gate,
        private readonly TableGate $tables,
    ) {}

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
        $query = DgFollow::query()->where('rule_id', $rule->id)->orderByDesc('id');
        if ($request->query('status') === 'failed') {
            $query->where('status', DgFollow::STATUS_FAILED);
        }
        $merge = RuleConfig::merge($rule->config);

        return response()->json([
            'rule' => [
                'id' => (int) $rule->id,
                'name' => (string) $rule->name,
                'target_system_id' => (int) $rule->target_system_id,
                'target_column_id' => (int) $rule->target_column_id,
                'target_definition_id' => (int) $rule->target_definition_id,
                'follow_enabled' => (bool) ($merge['follow']['enabled'] ?? false),
            ],
            'failed_count' => DgFollow::query()->where('rule_id', $rule->id)->where('status', DgFollow::STATUS_FAILED)->count(),
            'items' => $query->limit($limit)->get()->map(fn (DgFollow $f): array => $this->shown($request, $rule, $f) + [
                'id' => (int) $f->id,
                'origin' => (string) $f->origin,
                'status' => (string) $f->status,
                'reason' => $f->reason,
                // 被更新的那张单据（并单出来的）
                'record_id' => (string) $f->dst_record_id,
                'record_title' => (string) ($f->record_title ?? ''),
                'updated_at' => $f->updated_at?->format('Y-m-d H:i:s'),
                // 更新了什么：{rows: [{record_id, title, state, changed: [列名]}], totals: [{label, value}]}
                'result' => is_array($f->result) ? $f->result : null,
                'can_retry' => $f->status === DgFollow::STATUS_FAILED,
                'hidden' => false,
            ])->values(),
        ]);
    }

    /** 重试一条没成的：按规则和单据现在的样子重新做一遍。重做是安全的（写的是「把这几格设成这几个值」） */
    public function retry(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $follow = DgFollow::query()->find($id);
        $rule = $follow === null ? null : DgRule::withTrashed()->find($follow->rule_id);
        $see = $follow === null ? TableGate::NONE : $this->tables->see($request, [[(int) $follow->dst_system_id, (int) $follow->dst_column_id], ...TableGate::ofRule($rule)]);
        if ($see === TableGate::DOWN) {
            return TableGate::unavailable();
        }
        // 牵涉到的表有一张没有设计权限，就当没有这一条（不说有没有）
        if ($follow === null || $see !== TableGate::ALL || ($rule === null && $request->attributes->get('level') !== 'super_admin')) {
            return response()->json(['code' => 'DOCGEN_FOLLOW_NOT_FOUND', 'message' => '这条记录不存在'], 404);
        }
        // XL：重试是改动，规则牵涉的系统都要在搭建范围里
        if ($deny = $this->gate->deny($request, $rule === null ? [PHP_INT_MAX] : BuildGate::ofRule($rule), '重试跟随更新')) {
            return $deny;
        }
        if ($follow->status !== DgFollow::STATUS_FAILED) {
            return response()->json(['code' => 'DOCGEN_NOT_RETRYABLE', 'message' => '这一条不需要重试'], 409);
        }
        $follow->forceFill([
            // 交给 worker 重做（手工点的那一次没成也一样；停止条件成立了就不更新）
            'status' => DgFollow::STATUS_PENDING,
            'tries' => 0,
            'reason' => null,
            'locked_at' => null,
        ])->save();

        return response()->json(['ok' => true, 'follow' => ['id' => (int) $follow->id, 'status' => (string) $follow->status]]);
    }

    /**
     * 手工「按来源更新」：把这张单据里并进来的每一行按来源单据现在的内容更新一遍，重算汇总数。
     * 请求里只说是哪张单据；按哪条规则、哪些来源，由服务端从关系表里查。
     */
    public function apply(Request $request): JsonResponse
    {
        $data = $request->validate([
            'system_id' => ['required', 'integer', 'min:1'],
            'column_id' => ['required', 'integer', 'min:1'],
            'record_id' => ['required', 'string', 'size:24', 'regex:/^[a-f0-9]{24}$/i'],
        ]);
        $userId = (int) $request->attributes->get('user_id');
        $state = $this->state($userId, (int) $data['system_id'], (int) $data['column_id'], strtolower($data['record_id']));
        if ($state === null) {
            // 看不到这张单据、它不是并单出来的：回得一样，不透露有没有
            return response()->json(['code' => 'DOCGEN_FOLLOW_UNAVAILABLE', 'message' => '这张单据不能按来源更新'], 404);
        }
        if (! $state['available']) {
            return response()->json(['code' => 'DOCGEN_FOLLOW_BLOCKED', 'message' => $state['reason']], 409);
        }
        $done = $this->runner->manual($state['rule'], $state['merge'], strtolower($data['record_id']), $userId);
        if ($done['outcome'] === FollowRunner::LATER) {
            return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => ($done['reason'] !== '' ? $done['reason'] : '暂时更新不了').'，请稍后再试'], 503);
        }
        if ($done['outcome'] === FollowRunner::FAILED && $done['result'] === null) {
            return response()->json(['code' => 'DOCGEN_FOLLOW_FAILED', 'message' => $done['reason']], 422);
        }

        return response()->json([
            'ok' => $done['outcome'] !== FollowRunner::FAILED,
            'outcome' => $done['outcome'],
            'message' => $done['reason'],
            'result' => $done['result'],
        ]);
    }

    /**
     * 这张单据能不能「按来源更新」（给「关联单据」面板显示按钮用，也给 apply 把关）。
     * 不是并单出来的、或者这个人看不到它：返回 null。
     *
     * @return array{available: bool, reason: string, rule: DgRule, merge: array<string, mixed>, rule_name: string}|null
     */
    public function state(int $userId, int $systemId, int $columnId, string $recordId): ?array
    {
        if ($systemId <= 0 || $columnId <= 0 || ! $this->forms->isRecordId($recordId)) {
            return null;
        }
        $link = DgLink::query()->where('dst_system_id', $systemId)->where('dst_column_id', $columnId)->where('dst_record_id', $recordId)
            ->where('status', DgLink::STATUS_ACTIVE)->whereNotNull('group_key')->orderBy('id')->first(['rule_id']);
        if ($link === null) {
            return null;
        }
        $rule = DgRule::query()->find($link->rule_id);
        $merge = $rule === null ? null : RuleConfig::merge($rule->config);
        if ($rule === null || $rule->split_mode !== DgRule::SPLIT_GROUP || $merge === null) {
            return null;
        }
        // 他得看得到这张单据（数据范围由表单服务按他的权限过滤）
        $access = $this->company->effectiveAccess($userId, $systemId, $columnId);
        $definitionId = $this->company->publishedDefinitionId((int) $rule->updated_by, $systemId, $columnId);
        $schema = $definitionId === null ? null : $this->forms->fieldSchema((int) $rule->updated_by, $systemId, (int) $definitionId);
        $detail = $schema === null || ! $access->canRead ? null : $this->forms->detail($userId, $systemId, (int) $definitionId, $recordId, $access);
        if ($detail === null) {
            return null;
        }
        $out = static fn (bool $available, string $reason): array => [
            'available' => $available, 'reason' => $reason, 'rule' => $rule, 'merge' => $merge, 'rule_name' => (string) $rule->name,
        ];
        if ($rule->status !== DgRule::STATUS_ENABLED) {
            return $out(false, '生成这张单据的规则已经停用，不能按来源更新');
        }
        if (! $access->canMutate) {
            return $out(false, '你没有修改这张单据的权限，不能按来源更新');
        }
        // 流程表单提交以后由审批流程管（平台不让直接改）；按来源更新走的是内部入口，不能替人绕过去
        $nodeType = $this->company->visibleColumns((int) $rule->updated_by, $systemId)[$columnId]['node_type'] ?? '';
        if ($nodeType !== 'form') {
            return $out(false, '这张单据是流程表单，提交以后由审批流程管，不能按来源更新');
        }
        $root = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];
        $blocked = $this->runner->blocked($merge, new FieldCatalog($schema), $root);

        return $blocked !== null ? $out(false, $blocked) : $out(true, '');
    }

    /**
     * 有一张表他没有设计权限（或者一时核对不了）：只留「有这么一条、成没成、什么时候」，内容隐去，也不给重试。
     *
     * @return array<string, mixed>
     */
    private function shown(Request $request, DgRule $rule, DgFollow $f): array
    {
        return $this->tables->see($request, [[(int) $f->dst_system_id, (int) $f->dst_column_id], ...TableGate::ofRule($rule)]) === TableGate::ALL ? [] : [
            'reason' => TableGate::HIDDEN, 'record_id' => '', 'record_title' => '', 'result' => null, 'can_retry' => false, 'hidden' => true,
        ];
    }

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        return $request->attributes->get('is_admin') === true
            ? null
            : response()->json(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以查看跟随更新的记录'], 403);
    }
}
