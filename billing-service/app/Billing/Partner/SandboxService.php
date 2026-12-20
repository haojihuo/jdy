<?php

namespace App\Billing\Partner;

use App\Billing\SubscriptionService;
use App\Billing\Support\BillingException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 沙箱企业（product/13 H8；P5 §4）。
 *
 * 登记（PUT /internal/billing/sandbox-companies）：记下 沙箱 → 原企业 / 付款企业 / 委托单 的别名，并把沙箱企业的订阅设成
 * SANDBOX 版（不售卖、永不过期 → 不跑生命周期；upstream_sync_status = SKIPPED → 不回写上游；平台客户列表排除）。
 * 之后沙箱企业的流量类用量（/reserve、/commit）记到付款企业名下（AttributionService）。可以重复 PUT 改付款企业。
 * 销毁（DELETE …/{sandbox_company_id}）：别名失效；订阅仍是 SANDBOX（企业本身由 company-service 销毁）。
 */
class SandboxService
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    /** @param array<string, mixed> $in */
    public function put(array $in, int $operator): array
    {
        $sid = (int) $in['sandbox_company_id'];
        $origin = (int) $in['origin_company_id'];
        $payer = (int) $in['payer_company_id'];
        if ($sid <= 0 || $origin <= 0 || $payer <= 0 || $sid === $origin) {
            throw BillingException::invalid('INVALID_SANDBOX', '沙箱企业、原企业、付款企业都要给，且沙箱企业不能是原企业');
        }
        // X1（R1 P1-4）：只能登记「新开的空企业」为沙箱——已有付费订单、或订阅已是 FREE / SANDBOX 以外版本的企业一律拒绝，
        // 防止拿到口令的人把真实客户改成 SANDBOX 版、再把它的用量记到别家头上。
        $sub0 = $this->subscriptions->find($sid);
        $hasPaid = DB::table('orders')->where('company_id', $sid)->whereIn('status', ['PAID', 'REFUNDED'])->exists();
        if ($hasPaid || ($sub0 !== null && ! in_array((string) $sub0->edition_code, ['SANDBOX', 'FREE'], true))) {
            throw BillingException::conflict('SANDBOX_TARGET_INVALID', '这家企业不是新开的沙箱企业（已有付费订单或在用其他版本），不能登记为沙箱', ['sandbox_company_id' => $sid]);
        }
        DB::transaction(function () use ($sid, $origin, $payer, $in, $operator): void {
            $now = now();
            $row = DB::table('sandbox_companies')->where('sandbox_company_id', $sid)->lockForUpdate()->first();
            $vals = [
                'origin_company_id' => $origin, 'payer_company_id' => $payer,
                'delegation_id' => isset($in['delegation_id']) ? mb_substr((string) $in['delegation_id'], 0, 64) : null,
                'status' => 'ACTIVE', 'deleted_at' => null, 'updated_at' => $now,
            ];
            if ($row === null) {
                DB::table('sandbox_companies')->insert(['sandbox_company_id' => $sid, 'created_at' => $now] + $vals);
            } else {
                DB::table('sandbox_companies')->where('id', $row->id)->update($vals);
            }
            $sub = $this->subscriptions->find($sid);
            if ($sub === null || $sub->edition_code !== 'SANDBOX') {
                $this->subscriptions->assign($sid, 'SANDBOX', null, null, $operator, '沙箱企业（委托 '.($vals['delegation_id'] ?? '-').'）', 'SANDBOX');
            }
            // 沙箱不回写上游 plan
            DB::table('subscriptions')->where('company_id', $sid)->update(['upstream_sync_status' => 'SKIPPED', 'upstream_sync_error' => '沙箱企业不写回', 'updated_at' => $now]);
        });

        return $this->present(DB::table('sandbox_companies')->where('sandbox_company_id', $sid)->first());
    }

    public function delete(int $sid): array
    {
        $row = DB::table('sandbox_companies')->where('sandbox_company_id', $sid)->first();
        if ($row === null) {
            throw BillingException::notFound('沙箱企业没有登记');
        }
        if ($row->status !== 'DELETED') {
            DB::table('sandbox_companies')->where('id', $row->id)->update(['status' => 'DELETED', 'deleted_at' => now(), 'updated_at' => now()]);
        }

        return $this->present(DB::table('sandbox_companies')->where('id', $row->id)->first());
    }

    /** @return array<string, mixed> */
    public function present(object $r): array
    {
        return [
            'sandbox_company_id' => (int) $r->sandbox_company_id,
            'origin_company_id' => (int) $r->origin_company_id,
            'payer_company_id' => (int) $r->payer_company_id,
            'delegation_id' => $r->delegation_id,
            'status' => $r->status,
            'deleted_at' => $r->deleted_at ? Carbon::parse($r->deleted_at)->toIso8601String() : null,
        ];
    }
}
