<?php

namespace App\Billing\CustomerOps;

use App\Billing\AuditLogger;
use App\Billing\Catalog;
use App\Billing\CompanyRegistry;
use App\Billing\SubscriptionService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\Upstream\UpstreamSync;
use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Y2 客户运维动作的 billing 侧最小内部接口（路由见 routes/customer_ops.php）。只被 custops-service 在运维单「复核通过」后调用；
 * 发起 / 复核 / 2FA / 双人都在 custops 做完了，这里只做：参数校验 → 执行 → 记 audit_logs（admin.customer_ops.*）→ 幂等回执。
 *
 * 口径：
 *   - 平台企业 / 身份桥企业（全面免计费）一律 422 OPS_EXEMPT_COMPANY（这些企业的计费只能改部署配置，同 CompaniesAdminController::flags）。
 *   - 改版本只走 billing 订阅（SubscriptionService::assign，同平台指派；不碰上游 company_subscriptions），由 UpstreamSync 回写上游；
 *     INTERNAL / SANDBOX 不能指派（422 OPS_EDITION_BLOCKED）。
 *   - 延期 / 赠送天数：在当前到期日（已过期则从现在）上顺延，版本、来源、待生效降级都不变；永不过期的订阅（免费版等）422 OPS_NOT_EXTENDABLE。
 *   - 赠送点数：pack_instances source=GRANT（同平台「赠送额度」）；赠送资源包：按包定义发一份（source=GRANT、pack_code=包），有效期按包（12M / 跟随套餐）或 valid_days。
 *   - 冻结：company_settings.auto_deduct_frozen / overage_suspended（同平台「企业标记」），scope = auto_deduct | overage | all。
 */
class CustomerOpsController extends Controller
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly CompanyRegistry $companies,
        private readonly SubscriptionService $subscriptions,
        private readonly UpstreamSync $sync,
        private readonly AuditLogger $audit,
    ) {}

    public function catalog(): JsonResponse
    {
        $editions = array_values(array_map(fn ($e) => ['code' => $e->code, 'name' => $e->name, 'rank' => (int) $e->rank],
            array_filter($this->catalog->editions(), fn ($e) => (int) $e->status === 1 && ! in_array($e->code, ['INTERNAL', 'SANDBOX'], true))));
        $packs = DB::table('packs')->where('status', 1)->orderBy('sort')->orderBy('id')->get()
            ->map(fn ($p) => ['code' => $p->code, 'name' => $p->name, 'meter_key' => $p->meter_key, 'amount' => (int) $p->amount, 'validity' => $p->validity])->all();
        $meters = array_values(array_map(fn ($m) => ['key' => $m->key, 'name' => $m->name, 'type' => $m->type, 'unit' => $m->unit],
            array_filter($this->catalog->meters(), fn ($m) => in_array($m->type, ['FLOW', 'STOCK'], true))));
        if (! \App\Billing\Points\PointsMode::on()) {
            return Api::ok(['editions' => $editions, 'packs' => $packs, 'meters' => $meters]);
        }
        // G2：点数模式下赠送默认送点数（points 排第一、带 default_meter）；折成点数的老计量项（算力点等）送了也不起作用，不再列出
        $legacy = \App\Billing\Points\PointsMode::legacyHidden();
        $meters = array_values(array_filter($meters, fn ($m) => ! in_array($m['key'], $legacy, true)));
        usort($meters, fn ($a, $b) => ($b['key'] === \App\Billing\Points\PointsMode::METER) <=> ($a['key'] === \App\Billing\Points\PointsMode::METER));

        return Api::ok(['editions' => $editions, 'packs' => $packs, 'meters' => $meters, 'points_mode' => true, 'default_meter' => \App\Billing\Points\PointsMode::METER]);
    }

    public function state(int $cid): JsonResponse
    {
        return Api::ok($this->snapshot($cid));
    }

    public function execute(Request $request, int $cid, string $op): JsonResponse
    {
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if (preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $key) !== 1) {
            throw BillingException::invalid('IDEMPOTENCY_KEY_REQUIRED', '缺少幂等键 Idempotency-Key');
        }
        $common = $request->validate([
            'reason' => 'required|string|max:500',
            'operator_user_id' => 'sometimes|nullable|integer|min:0',
            'ops_request_id' => 'sometimes|nullable|integer|min:1',
        ]);
        $in = $request->validate(match ($op) {
            'freeze' => ['frozen' => 'required|boolean', 'scope' => 'sometimes|nullable|in:auto_deduct,overage,all'],
            'extend' => ['days' => 'required|integer|min:1|max:366', 'kind' => 'sometimes|nullable|in:EXTEND,GIFT_DAYS'],
            'grant' => [
                'meter' => 'required_without:pack_code|nullable|string|max:48',
                'qty' => 'required_with:meter|nullable|integer|min:1|max:100000000',
                'pack_code' => 'required_without:meter|nullable|string|max:48',
                'valid_days' => 'sometimes|nullable|integer|min:1|max:3650',
            ],
            'edition' => ['edition_code' => 'required|string|max:32', 'expires_at' => 'sometimes|nullable|date_format:Y-m-d', 'cycle' => 'sometimes|nullable|in:MONTH,YEAR'],
        });
        $operator = (int) ($common['operator_user_id'] ?? 0);
        $remark = mb_substr('平台运维单'.(isset($common['ops_request_id']) ? ' #'.$common['ops_request_id'] : '').'：'.trim((string) $common['reason']), 0, 255);

        if (($replay = $this->replay($key, $cid, $op)) !== null) {
            return $replay;
        }
        if ($this->companies->isPlatform($cid) || $this->companies->isBridge($cid)) {
            throw BillingException::invalid('OPS_EXEMPT_COMPANY', '平台企业 / 身份桥企业全面免计费，不能在客户中心做计费运维动作');
        }

        try {
            $result = DB::transaction(function () use ($cid, $op, $in, $operator, $remark, $key, $common, $request): array {
                $before = $this->snapshot($cid);
                $result = match ($op) {
                    'freeze' => $this->freeze($cid, (bool) $in['frozen'], (string) ($in['scope'] ?? 'all'), $remark),
                    'extend' => $this->extend($cid, (int) $in['days'], (string) ($in['kind'] ?? 'EXTEND'), $operator, $remark),
                    'grant' => $this->grant($cid, $in, $operator, $remark),
                    'edition' => $this->edition($cid, $in, $operator, $remark),
                };
                $this->audit->log($request, 'admin.customer_ops.'.$op, 'company', $cid, $before,
                    ['result' => $result, 'ops_request_id' => $common['ops_request_id'] ?? null, 'remark' => $remark], $operator);
                DB::table('customer_ops_receipts')->insert([
                    'idempotency_key' => $key, 'company_id' => $cid, 'op' => $op,
                    'request' => json_encode($in, JSON_UNESCAPED_UNICODE), 'response' => json_encode($result, JSON_UNESCAPED_UNICODE),
                    'ops_request_id' => $common['ops_request_id'] ?? null, 'operator_user_id' => $operator, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return $result;
            });
        } catch (QueryException $e) {
            // 并发的同一个幂等键：另一边已经落库，回它的结果
            if (($replay = $this->replay($key, $cid, $op)) !== null) {
                return $replay;
            }
            throw $e;
        }
        if (in_array($op, ['extend', 'edition'], true)) {
            $result['upstream_sync_status'] = $this->sync->syncCompany($cid);
        }

        return Api::ok($result + ['replayed' => false]);
    }

    private function replay(string $key, int $cid, string $op): ?JsonResponse
    {
        $r = DB::table('customer_ops_receipts')->where('idempotency_key', $key)->first();
        if ($r === null) {
            return null;
        }
        if ((int) $r->company_id !== $cid || $r->op !== $op) {
            throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经用于另一个动作');
        }

        return Api::ok((array) json_decode((string) $r->response, true) + ['replayed' => true]);
    }

    /** @return array<string, mixed> */
    private function snapshot(int $cid): array
    {
        $sub = $this->subscriptions->find($cid);
        $s = DB::table('company_settings')->where('company_id', $cid)->first();
        $iso = static fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;

        return [
            'company_id' => $cid,
            'edition_code' => $sub?->edition_code,
            'edition_name' => $sub ? $this->catalog->edition((string) $sub->edition_code)?->name : null,
            'status' => $sub === null ? null : ($sub->is_trial ? 'TRIAL' : $sub->status),
            'expires_at' => $iso($sub?->expires_at),
            'grace_ends_at' => $iso($sub?->grace_ends_at),
            'pending_edition_code' => $sub?->pending_edition_code,
            'auto_deduct_frozen' => (bool) ($s->auto_deduct_frozen ?? false),
            'overage_suspended' => (bool) ($s->overage_suspended ?? false),
            'exempt' => $this->companies->isPlatform($cid) || $this->companies->isBridge($cid),
        ];
    }

    /** @return array<string, mixed> */
    private function freeze(int $cid, bool $frozen, string $scope, string $remark): array
    {
        $this->companies->lock($cid);
        $row = [];
        if (in_array($scope, ['auto_deduct', 'all'], true)) {
            $row['auto_deduct_frozen'] = $frozen;
            $row['frozen_reason'] = $frozen ? $remark : null;
        }
        if (in_array($scope, ['overage', 'all'], true)) {
            $row['overage_suspended'] = $frozen;
        }
        DB::table('company_settings')->where('company_id', $cid)->update($row + ['updated_at' => now()]);
        $s = $this->companies->settings($cid);

        return ['status' => $frozen ? 'frozen' : 'unfrozen', 'scope' => $scope,
            'auto_deduct_frozen' => (bool) $s->auto_deduct_frozen, 'overage_suspended' => (bool) $s->overage_suspended];
    }

    /** @return array<string, mixed> */
    private function extend(int $cid, int $days, string $kind, int $operator, string $remark): array
    {
        $this->subscriptions->current($cid);   // 没有订阅就按 D4 开免费版；到期的先推进生命周期
        $sub = DB::table('subscriptions')->where('company_id', $cid)->lockForUpdate()->first();
        if ($sub->expires_at === null) {
            throw BillingException::invalid('OPS_NOT_EXTENDABLE', '当前订阅（'.$sub->edition_code.'）没有到期日，不能延期；要给付费版本请用「改版本」');
        }
        $base = Carbon::parse($sub->expires_at)->max(now());
        $new = $base->copy()->addDays($days);
        $this->subscriptions->apply($sub, [
            'expires_at' => $new,
            'grace_ends_at' => $new->copy()->addDays((int) config('billing.grace_days')),
            'status' => 'ACTIVE',
            // 待生效的（已付款）降级保留，到新的到期日照常生效
            'pending_edition_code' => $sub->pending_edition_code, 'pending_cycle' => $sub->pending_cycle,
            'pending_months' => (int) $sub->pending_months, 'pending_order_no' => $sub->pending_order_no,
        ], $kind === 'GIFT_DAYS' ? 'OPS_GIFT_DAYS' : 'OPS_EXTEND', null, $operator, $remark);

        return ['status' => 'extended', 'edition_code' => $sub->edition_code, 'days' => $days, 'kind' => $kind,
            'from_expires_at' => Carbon::parse($sub->expires_at)->toIso8601String(), 'expires_at' => $new->toIso8601String()];
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private function grant(int $cid, array $in, int $operator, string $remark): array
    {
        $packCode = isset($in['pack_code']) && $in['pack_code'] !== null ? strtoupper((string) $in['pack_code']) : null;
        if ($packCode !== null) {
            $pack = $this->catalog->pack($packCode);
            if ($pack === null || (int) $pack->status !== 1) {
                throw BillingException::invalid('OPS_PACK_NOT_FOUND', '没有这个资源包（或已下架）：'.$packCode);
            }
            $meter = (string) $pack->meter_key;
            $qty = (int) $pack->amount;
            if (! empty($in['valid_days'])) {
                $expires = now()->addDays((int) $in['valid_days']);
            } else {
                $sub = $this->subscriptions->find($cid);
                $expires = ($pack->validity === '12M' || $sub?->expires_at === null) ? now()->addMonthsNoOverflow(12) : Carbon::parse($sub->expires_at);
            }
        } else {
            $m = $this->catalog->meterOrFail((string) $in['meter']);
            if (! in_array($m->type, ['FLOW', 'STOCK'], true)) {
                throw BillingException::invalid('GRANT_METER_INVALID', '只能赠送月度用量或存量类计量项');
            }
            $meter = (string) $m->key;
            $qty = (int) $in['qty'];
            $expires = now()->addDays((int) ($in['valid_days'] ?? 365));
        }
        if ($expires->lte(now())) {
            throw BillingException::invalid('INVALID_EXPIRES_AT', '有效期必须晚于现在');
        }
        $pid = DB::table('pack_instances')->insertGetId([
            'company_id' => $cid, 'pack_code' => $packCode, 'meter_key' => $meter, 'total' => $qty, 'used' => 0,
            'source' => 'GRANT', 'starts_at' => now(), 'expires_at' => $expires, 'remark' => $remark,
            'created_by' => $operator, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['status' => 'granted', 'pack_instance_ids' => [$pid], 'meter' => $meter, 'qty' => $qty, 'pack_code' => $packCode,
            'expires_at' => $expires->toIso8601String()];
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    private function edition(int $cid, array $in, int $operator, string $remark): array
    {
        $code = strtoupper((string) $in['edition_code']);
        if (in_array($code, ['INTERNAL', 'SANDBOX'], true)) {
            throw BillingException::invalid('OPS_EDITION_BLOCKED', '内部版 / 沙箱版不能在客户中心指派');
        }
        $edition = $this->catalog->editionOrFail($code);
        if ((int) $edition->status !== 1) {
            throw BillingException::invalid('OPS_EDITION_BLOCKED', '这个版本已停用：'.$code);
        }
        $expires = ! empty($in['expires_at']) ? Carbon::parse((string) $in['expires_at'])->endOfDay() : null;
        $before = $this->subscriptions->find($cid);
        $sub = $this->subscriptions->assign($cid, $code, $expires, $in['cycle'] ?? null, $operator, $remark);
        $warnings = $sub->warnings ?? [];

        return ['status' => 'assigned', 'from_edition_code' => $before?->edition_code, 'edition_code' => $sub->edition_code,
            'expires_at' => $sub->expires_at ? Carbon::parse($sub->expires_at)->toIso8601String() : null, 'warnings' => $warnings];
    }
}
