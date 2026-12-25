<?php

namespace App\Http\Controllers\Release;

use App\Billing\AuditLogger;
use App\Billing\Catalog;
use App\Billing\Release\Day;
use App\Billing\Release\ReleaseBatches;
use App\Billing\Release\ReleaseCases;
use App\Billing\Release\ReleaseConfig;
use App\Billing\Release\ReleaseGates;
use App\Billing\Release\ReleaseHolds;
use App\Billing\Release\ReleaseNotices;
use App\Billing\Release\ReleaseRules;
use App\Billing\Release\Runtime;
use App\Billing\Release\Switches;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\Upstream\UpstreamClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/** 平台端：custops-service 批准后调。操作人编号由 custops 从登录身份取，请求里带过来只做记录和「两个人」核对。 */
class PlatformController
{
    public function __construct(
        private readonly ReleaseCases $cases,
        private readonly ReleaseRules $rules,
        private readonly ReleaseBatches $batches,
        private readonly ReleaseGates $gates,
        private readonly Runtime $runtime,
        private readonly Catalog $catalog,
        private readonly UpstreamClient $upstream,
        private readonly AuditLogger $audit,
    ) {}

    // ------------------------------------------------------------ 看

    public function cases(Request $request): JsonResponse
    {
        $in = $request->validate([
            'status' => 'sometimes|nullable|in:BUFFER,KEPT,RECOVERED,PURGING,PURGED', 'held' => 'sometimes|nullable|boolean', 'edition' => 'sometimes|nullable|string|max:32',
            'days_max' => 'sometimes|nullable|integer|min:0|max:1000', 'company_id' => 'sometimes|nullable|integer|min:1',
            'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        $q = DB::table('rel_cases')->where('scope', 'COMPANY')
            ->when($in['status'] ?? null, static fn ($q, $v) => $q->where('status', $v), static fn ($q) => $q->where('status', '!=', 'RECOVERED'))
            ->when($in['edition'] ?? null, static fn ($q, $v) => $q->where('edition_from', $v))
            ->when($in['company_id'] ?? null, static fn ($q, $v) => $q->where('company_id', $v))
            ->when($in['held'] ?? null, static fn ($q) => $q->whereNotNull('holds')->where('holds', '!=', '[]'))
            ->when(isset($in['days_max']), static function ($q) use ($in): void {
                $to = Day::add(Day::today(), (int) $in['days_max'] - 1);
                $q->where(static fn ($w) => $w->where(static fn ($x) => $x->where('status', 'BUFFER')->whereDate('due_on', '<=', $to))
                    ->orWhere(static fn ($x) => $x->where('status', 'KEPT')->whereDate('keep_until', '<=', $to)));
            });
        [$rows, $page] = $this->page($q->orderByRaw("case when status='BUFFER' then due_on else keep_until end")->orderBy('id'), $in);
        $live = DB::table('rel_cases')->where('scope', 'COMPANY')->whereIn('status', ReleaseCases::ACTIVE)->get(['status', 'holds', 'keep_until']);

        return Api::ok(['summary' => [
            'buffer' => $live->where('status', 'BUFFER')->count(), 'kept' => $live->where('status', 'KEPT')->count(),
            'purge_soon' => $live->filter(static fn ($c): bool => $c->status === 'KEPT' && Day::until((string) $c->keep_until) <= 30)->count(),
            'held' => $live->filter(static fn ($c): bool => (array) json_decode((string) $c->holds, true) !== [])->count(),
        ], 'items' => $this->present($rows)] + $page);
    }

    public function case(int $id): JsonResponse
    {
        $c = $this->find($id);
        $out = $this->present([$c])[0];
        $out['events'] = DB::table('rel_events')->where('case_id', $id)->orderByDesc('id')->limit(200)->get()->map(static fn ($e): array => [
            'id' => (int) $e->id, 'action' => $e->action, 'from_status' => $e->from_status, 'to_status' => $e->to_status, 'actor' => $e->actor,
            'at' => Day::iso($e->created_at), 'detail' => json_decode((string) $e->detail, true),
        ])->all();
        $out['notices'] = $this->presentNotices(DB::table('rel_notices')->where('case_id', $id)->orderByDesc('id')->limit(200)->get()->all());
        $out['manifest'] = json_decode((string) $c->manifest, true);
        $out['purge_state'] = json_decode((string) $c->purge_state, true);

        return Api::ok($out);
    }

    /** 谁发起了整包导出、下载了哪一卷 */
    public function exports(Request $request, \App\Billing\Release\Export\Exports $exports): JsonResponse
    {
        $in = $request->validate(['company_id' => 'sometimes|nullable|integer|min:1']);

        return Api::ok(['items' => $exports->platformList(isset($in['company_id']) ? (int) $in['company_id'] : null)]);
    }

    public function rules(): JsonResponse
    {
        $good = $this->rules->goodBatches();
        $active = $this->rules->active();

        return Api::ok([
            'active' => $active === null ? null : $this->presentRule($active),
            'defaults' => ReleaseConfig::DEFAULTS, 'limits' => ReleaseConfig::LIMITS, 'labels' => ReleaseConfig::LABELS,
            'history' => DB::table('rel_rules')->orderByDesc('version')->limit(50)->get()->map(function ($r): array {
                $r->config = array_replace(ReleaseConfig::DEFAULTS, (array) json_decode((string) $r->config, true));

                return $this->presentRule($r);
            })->all(),
            'auto' => ['allowed' => $good >= ReleaseRules::GOOD_BATCHES_FOR_AUTO, 'good_batches' => $good, 'need' => ReleaseRules::GOOD_BATCHES_FOR_AUTO],
        ]);
    }

    public function batches(Request $request): JsonResponse
    {
        $in = $request->validate(['kind' => 'sometimes|nullable|in:FREEZE,PURGE', 'status' => 'sometimes|nullable|string|max:12', 'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100']);
        $this->batches->expire();
        [$rows, $page] = $this->page(DB::table('rel_batches')->when($in['kind'] ?? null, static fn ($q, $v) => $q->where('kind', $v))
            ->when($in['status'] ?? null, static fn ($q, $v) => $q->where('status', $v))->orderByDesc('id'), $in);
        $all = array_map(static fn (object $b): array => (array) json_decode((string) $b->items, true), $rows);
        $names = $this->names(array_merge([], ...array_map(static fn (array $i): array => array_column($i, 'company_id'), $all)));

        return Api::ok(['items' => array_map(static fn (object $b, array $items): array => [
            'id' => (int) $b->id, 'batch_no' => $b->batch_no, 'kind' => $b->kind, 'status' => $b->status, 'count' => count($items),
            'items' => array_map(static fn (array $i): array => $i + ['company_name' => $names[$i['company_id']] ?? '企业 #'.$i['company_id']], $items),
            'created_at' => Day::iso($b->created_at), 'approved_at' => Day::iso($b->approved_at), 'expires_at' => Day::iso($b->expires_at), 'auto_after' => Day::iso($b->auto_after),
            'report' => json_decode((string) $b->report, true), 'can' => $b->kind === 'PURGE' && $b->status === 'DRAFT' ? ['approve'] : [],
        ], $rows, $all)] + $page);
    }

    public function notices(Request $request): JsonResponse
    {
        $in = $request->validate(['case_id' => 'sometimes|nullable|integer|min:1', 'status' => 'sometimes|nullable|string|max:12', 'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100']);
        [$rows, $page] = $this->page(DB::table('rel_notices')->when($in['case_id'] ?? null, static fn ($q, $v) => $q->where('case_id', $v))
            ->when($in['status'] ?? null, static fn ($q, $v) => $q->where('status', $v))->orderByDesc('id'), $in);

        return Api::ok(['items' => $this->presentNotices($rows)] + $page);
    }

    public function runtime(): JsonResponse
    {
        $r = $this->runtime->row();
        $freeze = $this->gates->freeze();

        return Api::ok([
            'site' => Switches::site(), 'site_ok' => Switches::site() !== null, 'enabled' => Switches::enabled(), 'freeze_enabled' => ! in_array(false, array_column($freeze, 'ok'), true), 'purge_enabled' => Switches::purge(),
            'paused' => (bool) $r->paused, 'paused_by' => $r->paused_by === null ? null : (int) $r->paused_by, 'paused_reason' => $r->paused_reason,
            'last_tick_at' => Day::iso($r->last_tick_at), 'clock_alert' => $r->clock_alert, 'gates' => $this->gates->all(), 'freeze_gates' => $freeze, 'gateway_alert' => $r->gateway_alert,
        ]);
    }

    // ------------------------------------------------------------ 改

    public function preview(Request $request): JsonResponse
    {
        $r = $this->rules->preview($this->config($request));
        $names = $this->names(array_column($r['items'], 'company_id'));
        $r['items'] = array_map(static fn (array $i): array => $i + ['company_name' => $names[$i['company_id']] ?? '企业 #'.$i['company_id']], $r['items']);

        return Api::ok($r);
    }

    public function applyRule(Request $request): JsonResponse
    {
        $in = $request->validate(['base_version' => 'required|integer|min:0'] + $this->twoPersons());
        $before = $this->rules->active();
        $r = $this->rules->apply($this->config($request), (int) $in['base_version'], (int) $in['request_id'], (int) $in['submitted_by'], (int) $in['approved_by'], $in['reason']);
        $this->audit->log($request, 'admin.release.rule', 'rel_rule', (string) $r->version, $before?->config, ['config' => json_decode((string) $r->config, true)] + $in, (int) $in['approved_by']);

        return Api::ok(['version' => (int) $r->version, 'effective_from' => Day::iso($r->effective_from)]);
    }

    public function approveBatch(Request $request, int $id): JsonResponse
    {
        $in = $request->validate($this->twoPersons());
        $b = $this->batches->approve($id, (int) $in['request_id'], (int) $in['submitted_by'], (int) $in['approved_by']);
        $this->audit->log($request, 'admin.release.batch', 'rel_batch', $id, null, $in, (int) $in['approved_by']);

        return Api::ok(['id' => $id, 'status' => $b->status, 'expires_at' => Day::iso($b->expires_at)]);
    }

    public function pause(Request $request): JsonResponse
    {
        $in = $request->validate(['reason' => 'required|string|max:500', 'operator_user_id' => 'required|integer|min:1']);
        $this->runtime->pause((int) $in['operator_user_id'], $in['reason']);
        $this->audit->log($request, 'admin.release.pause', 'rel_runtime', 1, null, $in, (int) $in['operator_user_id']);

        return $this->runtime();
    }

    public function resume(Request $request): JsonResponse
    {
        $in = $request->validate($this->twoPersons());
        $this->runtime->resume((int) $in['submitted_by'], (int) $in['approved_by'], $in['reason'], (int) $in['request_id']);
        $this->audit->log($request, 'admin.release.resume', 'rel_runtime', 1, null, $in, (int) $in['approved_by']);

        return $this->runtime();
    }

    public function phone(Request $request, int $id, ReleaseNotices $notices): JsonResponse
    {
        $in = $request->validate(['result' => 'required|in:REACHED,FAILED', 'note' => 'required|string|max:500', 'operator_user_id' => 'required|integer|min:1']);
        $c = $this->find($id);
        if (! in_array($c->status, ReleaseCases::ACTIVE, true)) {
            throw BillingException::conflict('RELEASE_STATE', '这条记录已经结束了');
        }
        $notices->phone($c, (int) $in['operator_user_id'], $in['result'] === 'REACHED', $in['note']);

        return $this->case($id);
    }

    /** 单家动作。必须带 Idempotency-Key（custops 用 cs-ops-<运维单号>），同键重放返回第一次的结果 */
    public function act(Request $request, int $cid, string $op): JsonResponse
    {
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if (preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $key) !== 1) {
            throw BillingException::invalid('IDEMPOTENCY_KEY_REQUIRED', '缺少幂等键 Idempotency-Key');
        }
        $in = $request->validate(['reason' => 'required|string|max:500', 'operator_user_id' => 'required|integer|min:1', 'submitter_user_id' => 'required|integer|min:1', 'ops_request_id' => 'sometimes|nullable|integer|min:1'] + match ($op) {
            'extend' => ['days' => 'required|integer|min:1|max:365'],
            'force' => ['codes' => 'required|array|min:1|max:2', 'codes.*' => 'string|in:'.implode(',', ReleaseHolds::FORCEABLE)],
            default => [],
        });
        Runtime::twoPersons((int) $in['submitter_user_id'], (int) $in['operator_user_id']);
        $name = 'release-'.$op;

        return DB::transaction(function () use ($request, $key, $cid, $op, $in, $name): JsonResponse {
            // 先占住幂等键：同一张单同时来两次，后来的等前一个提交完再读到结果
            $new = DB::table('customer_ops_receipts')->insertOrIgnore([
                'idempotency_key' => $key, 'company_id' => $cid, 'op' => mb_substr($name, 0, 16), 'request' => json_encode($in, JSON_UNESCAPED_UNICODE), 'response' => '{}',
                'ops_request_id' => $in['ops_request_id'] ?? null, 'operator_user_id' => $in['operator_user_id'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($new !== 1) {
                $r = DB::table('customer_ops_receipts')->where('idempotency_key', $key)->lockForUpdate()->first();
                if ((int) $r->company_id !== $cid || $r->op !== $name) {
                    throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经用于另一个动作');
                }

                return Api::ok((array) json_decode((string) $r->response, true) + ['replayed' => true]);
            }
            $result = $this->cases->act($cid, $op, $in, (int) $in['operator_user_id'], $in['reason']);
            DB::table('customer_ops_receipts')->where('idempotency_key', $key)->update(['response' => json_encode($result, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            $this->audit->log($request, 'admin.release.'.$op, 'company', $cid, null, $in + ['result' => $result], (int) $in['operator_user_id']);

            return Api::ok($result + ['replayed' => false]);
        });
    }

    // ------------------------------------------------------------ 小工具

    /** @return array<string, string> */
    private function twoPersons(): array
    {
        return ['request_id' => 'required|integer|min:1', 'submitted_by' => 'required|integer|min:1', 'approved_by' => 'required|integer|min:1', 'reason' => 'required|string|max:500'];
    }

    /** 键里有点号，不能用 validate 的写法取 @return array<string, mixed> */
    private function config(Request $request): array
    {
        $c = $request->json()->all()['config'] ?? null;
        if (! is_array($c) || $c === []) {
            throw BillingException::invalid('RELEASE_RULE_RANGE', '没有要改的设置');
        }

        return $c;
    }

    private function find(int $id): object
    {
        return DB::table('rel_cases')->where('id', $id)->first() ?? throw BillingException::notFound('没有这条记录');
    }

    /** @return array{list<object>, array{total: int, page: int, per_page: int}} */
    private function page($q, array $in): array
    {
        $page = (int) ($in['page'] ?? 1);
        $per = (int) ($in['per_page'] ?? 20);
        $total = (clone $q)->reorder()->count();

        return [$q->forPage($page, $per)->get()->all(), ['total' => $total, 'page' => $page, 'per_page' => $per]];
    }

    /** @param list<object> $rows @return list<array<string, mixed>> */
    private function present(array $rows): array
    {
        $ids = array_map(static fn (object $c): int => (int) $c->company_id, $rows);
        $names = $this->names($ids);
        $usage = DB::table('stock_report_values')->whereIn('company_id', $ids)->whereIn('meter_key', ['max_records', 'storage_mb'])
            ->groupBy('company_id', 'meter_key')->selectRaw('company_id, meter_key, sum(value) as v')->get()->keyBy(static fn ($r): string => $r->company_id.':'.$r->meter_key);
        $sent = DB::table('rel_notices')->whereIn('case_id', array_map(static fn (object $c): int => (int) $c->id, $rows))->get(['case_id', 'kind', 'status', 'sent_at'])->groupBy('case_id');

        return array_map(function (object $c) use ($names, $usage, $sent): array {
            $cid = (int) $c->company_id;
            $live = in_array($c->status, ReleaseCases::ACTIVE, true);
            [$action, $last] = $live ? ReleaseCases::next($c) : [null, null];
            $n = $sent->get($c->id, collect());
            $lastSent = $n->whereNotNull('sent_at')->sortByDesc('sent_at')->first();
            $holds = (array) json_decode((string) $c->holds, true);

            return [
                'id' => (int) $c->id, 'scope' => $c->scope, 'company_id' => $cid, 'company_name' => $names[$cid] ?? '企业 #'.$cid,
                'edition_from' => ['code' => $c->edition_from, 'name' => $this->catalog->edition((string) $c->edition_from)?->name],
                'expired_on' => substr((string) $c->expired_on, 0, 10), 'frozen_on' => $c->frozen_at === null ? null : Day::of($c->frozen_at), 'status' => $c->status,
                'next_action' => $action, 'next_on' => $last === null ? null : Day::add($last, 1), 'days_left' => $last === null ? null : max(0, Day::until($last) + 1),
                'records' => isset($usage[$cid.':max_records']) ? (int) $usage[$cid.':max_records']->v : null, 'storage_mb' => isset($usage[$cid.':storage_mb']) ? (int) $usage[$cid.':storage_mb']->v : null,
                'notice' => [
                    'sent' => $n->whereIn('status', ['SENT', 'REACHED'])->count(), 'delivered' => $n->where('status', 'REACHED')->count(), 'failed' => $n->where('status', 'FAILED')->count(),
                    'last_at' => $lastSent === null ? null : Day::iso($lastSent->sent_at), 'last_kind' => $lastSent?->kind,
                ],
                'holds' => $holds, 'held' => $holds !== [], 'paused' => $c->paused_at !== null, 'paused_reason' => $c->paused_reason, 'manual_required' => (bool) $c->manual_required,
                'recovered_kind' => $c->recovered_kind, 'rule_version' => (int) $c->rule_version, 'version' => (int) $c->version, 'can' => $this->can($c, $holds),
            ];
        }, $rows);
    }

    /** @param list<array<string, mixed>> $holds @return list<string> */
    private function can(object $c, array $holds): array
    {
        if (! in_array($c->status, ReleaseCases::ACTIVE, true)) {
            return [];
        }
        $force = array_filter($holds, static fn (array $h): bool => ! $h['unknown'] && in_array($h['code'], ReleaseHolds::FORCEABLE, true)) !== [];

        return array_values(array_filter(['extend', $c->paused_at === null ? 'pause' : 'unpause', $c->status === 'KEPT' ? 'restore' : null, $force ? 'force' : null, 'phone']));
    }

    /** @param list<object> $rows @return list<array<string, mixed>> */
    private function presentNotices(array $rows): array
    {
        $names = $this->names(array_map(static fn (object $n): int => (int) $n->company_id, $rows));

        return array_map(static fn (object $n): array => [
            'id' => (int) $n->id, 'case_id' => (int) $n->case_id, 'company_id' => (int) $n->company_id, 'company_name' => $names[(int) $n->company_id] ?? '企业 #'.$n->company_id,
            'kind' => $n->kind, 'day_mark' => (int) $n->day_mark, 'channel' => $n->channel, 'user_id' => (int) $n->user_id, 'status' => $n->status, 'error' => $n->error,
            'at' => Day::iso($n->sent_at ?? $n->created_at), 'title' => $n->title, 'content' => $n->content,
        ], $rows);
    }

    /** @return array<string, mixed> */
    private function presentRule(object $r): array
    {
        return ['version' => (int) $r->version, 'status' => $r->status, 'config' => $r->config, 'effective_from' => Day::iso($r->effective_from),
            'submitted_by' => (int) $r->submitted_by, 'approved_by' => (int) $r->approved_by, 'reason' => $r->reason, 'created_at' => Day::iso($r->created_at)];
    }

    /** 查不到名称就显示编号，不影响列表 @param list<int> $ids @return array<int, string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        try {
            $r = $this->upstream->resolveNames(array_slice($ids, 0, 500));
            $out = [];
            foreach ((array) ($r['data'] ?? $r['items'] ?? $r) as $k => $v) {
                $id = is_array($v) ? (int) ($v['id'] ?? $v['company_id'] ?? 0) : (int) $k;
                $name = is_array($v) ? ($v['name'] ?? $v['company_name'] ?? null) : $v;
                if ($id > 0 && is_string($name) && $name !== '') {
                    $out[$id] = $name;
                }
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }
}
