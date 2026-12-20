<?php

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Scoring\Rescorer;
use App\Scoring\RuleChangeService;
use App\Scoring\RuleRepository;
use App\Scoring\RuleSet;
use App\Support\Api;
use App\Support\CustopsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/**
 * 画像评分规则版本页（X3 / 契约 23 C6 + E2）。路径都相对 /api/v1/platform/customer-center：
 *   GET  /score-rules                         生效规则 + 参数说明 + 版本列表 + 待复核单
 *   GET  /score-rules/versions/{v}            某版本完整规则 + 与上一版的逐项 diff
 *   POST /score-rules/preview                 试算（不写库）：{config} → 校验后的规则、diff、新旧分布对比
 *   POST /score-rules/changes                 提交：{base_version, reason, title?, config?} 或回滚 {base_version, reason, rollback_to} → ReviewChange
 *   以下四个按 product/admin-handoff/X4-双审组件.md §1 同形（前端 createReviewApi('/api/v1/platform/customer-center/score-rules')）：
 *   GET  /score-rules/changes?status=pending|history|all&limit=50   → {items: ReviewChange[], pending_count}
 *   POST /score-rules/changes/{id}/approve    {note?}   复核通过（另一位平台管理员）→ 新版本生效并立即重算
 *   POST /score-rules/changes/{id}/reject     {reason}  拒绝（必须写原因）
 *   POST /score-rules/changes/{id}/withdraw   {reason?} 撤回（提交人）
 * 写操作都记审计（jdy-log-client，action score_rule.change_submit|change_approve|change_reject|change_withdraw）：提交 / 复核 L2，拒绝 / 撤回 L1。
 */
class ScoreRuleController extends Controller
{
    public function __construct(
        private readonly RuleRepository $rules,
        private readonly RuleChangeService $changes,
        private readonly Rescorer $rescorer,
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $active = $this->rules->active();
        $row = $this->rules->find($active['version']);
        $pending = $this->changes->list($this->uid($request), 'pending', 1)['items'][0] ?? null;

        return Api::ok([
            'active' => ($row ?? ['version' => $active['version'], 'name' => '缺省规则', 'status' => 'active']) + ['config' => $active['config']],
            'schema' => RuleSet::schema(),
            'defaults' => RuleSet::defaults(),
            'versions' => $this->rules->versions(),
            'pending' => $pending,
            'snapshot_companies' => $this->rescorer->count(),
            'rescore_limit' => (int) config('custops.score.rescore_limit', 5000),
        ]);
    }

    public function version(int $version): JsonResponse
    {
        $row = $this->rules->find($version);
        if ($row === null) {
            throw new CustopsException('NOT_FOUND', '没有这个规则版本', 404);
        }
        $prev = $version > 1 ? $this->rules->find($version - 1) : null;
        $row['diff_from_previous'] = $prev === null ? [] : RuleSet::diff((array) $prev['config'], (array) $row['config']);

        return Api::ok($row);
    }

    public function preview(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['config' => 'present|array'])->validate();
        // 试算要把全部快照重算一遍：同一个人 3 秒内一次
        if (! Cache::add('cs:rule-preview:'.$this->uid($request), 1, 3)) {
            throw new CustopsException('HTTP_429', '试算太频繁，请稍后再试', 429);
        }
        $active = $this->rules->active();
        $config = RuleSet::normalize((array) $v['config'], $active['config']);
        $preview = $this->rescorer->count() <= (int) config('custops.score.rescore_limit', 5000)
            ? $this->rescorer->preview($config, $active['version'] + 1) : null;

        return Api::ok(['config' => $config, 'items' => RuleSet::diff($active['config'], $config), 'base_version' => $active['version'], 'preview' => $preview]);
    }

    public function listChanges(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'status' => 'nullable|in:pending,history,all',
            'limit' => 'nullable|integer|min:1|max:200',
        ])->validate();

        return Api::ok($this->changes->list($this->uid($request), (string) ($v['status'] ?? 'all'), (int) ($v['limit'] ?? 50)));
    }

    public function submit(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'base_version' => 'required|integer|min:1',
            'reason' => 'required|string|min:2|max:500',
            'title' => 'nullable|string|max:100',
            'config' => 'nullable|array|required_without:rollback_to',
            'rollback_to' => 'nullable|integer|min:1|required_without:config',
        ])->validate();
        $uid = $this->uid($request);
        try {
            $c = $this->changes->submit($uid, isset($v['rollback_to']) ? null : (array) $v['config'], isset($v['rollback_to']) ? (int) $v['rollback_to'] : null,
                (int) $v['base_version'], trim((string) ($v['title'] ?? '')), trim((string) $v['reason']));
        } catch (CustopsException $e) {
            $this->audit->record($request, 'score_rule.change_submit', 'L2', null, 'score_rule_change', null, 'fail', $e->errorCode,
                ['base_version' => (int) $v['base_version'], 'rollback_to' => $v['rollback_to'] ?? null]);
            throw $e;
        }
        $this->audit->record($request, 'score_rule.change_submit', 'L2', null, 'score_rule_change', (string) $c['id'], 'success', null, [
            'kind' => $c['meta']['kind'], 'base_version' => $c['meta']['base_version'], 'rollback_to' => $c['meta']['rollback_to'],
            'changed' => array_map(fn ($i) => ['key' => $i['key'], 'before' => $i['before'], 'after' => $i['after']], $c['diff']),
        ]);

        return Api::ok($c, 'ok', 201);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $note = (string) (Validator::make($request->all(), ['note' => 'nullable|string|max:500'])->validate()['note'] ?? '');

        return $this->decide($request, $id, 'approve', fn (int $uid) => $this->changes->approve($id, $uid, trim($note)));
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        // X4：拒绝原因在 reason（兼容旧的 note）；空 / 全空白 → 422 REASON_REQUIRED（由 RuleChangeService 判）
        $v = Validator::make($request->all(), ['reason' => 'nullable|string|max:500', 'note' => 'nullable|string|max:500'])->validate();
        $reason = trim((string) ($v['reason'] ?? $v['note'] ?? ''));

        return $this->decide($request, $id, 'reject', fn (int $uid) => $this->changes->reject($id, $uid, $reason));
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $reason = (string) (Validator::make($request->all(), ['reason' => 'nullable|string|max:500'])->validate()['reason'] ?? '');

        return $this->decide($request, $id, 'withdraw', fn (int $uid) => $this->changes->withdraw($id, $uid, $reason));
    }

    private function decide(Request $request, int $id, string $action, callable $fn): JsonResponse
    {
        $level = $action === 'approve' ? 'L2' : 'L1';
        try {
            $out = $fn($this->uid($request));
        } catch (CustopsException $e) {
            $this->audit->record($request, 'score_rule.change_'.$action, $level, null, 'score_rule_change', (string) $id, 'fail', $e->errorCode);
            throw $e;
        }
        $detail = $action === 'approve' ? ['version' => $out['meta']['result_version'], 'rescored' => $out['meta']['rescored'] ?? null] : ['status' => $out['status']];
        $this->audit->record($request, 'score_rule.change_'.$action, $level, null, 'score_rule_change', (string) $id, 'success', null, $detail);

        return Api::ok($out);
    }

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }
}
