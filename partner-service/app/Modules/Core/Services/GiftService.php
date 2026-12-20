<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 入驻礼包（P1 §3.5，契约 H6）。
 * - 同一主体在同一角色类型下，同一礼包项终身只发一次（pt_gift_grants 唯一键）；退出后重新入驻不再发。
 * - 升级到更高档只补发差额：同类（类型 + 计量项 / 版本 / 钱包）新档数量 − 已发数量，不为负。
 * - 发放时点：ON_ACTIVATE（生效时）/ AFTER_DAYS（生效满 N 天，期间没被暂停或冻结）/ ON_FIRST_RENEW（首次续费）。
 * - 退出收回：clawback=UNUSED 的项调 billing 收回未用部分；赠企业套餐月数已生效的不收回，未用的券作废。
 * billing 的 gifts 接口按项返回引用（items[].ref 或 refs[]），我方存进 billing_ref；自然人主体没有租户，不发。
 */
class GiftService
{
    public function __construct(private readonly BillingClient $billing, private readonly PlanCatalog $plans, private readonly Outbox $outbox) {}

    /** 身份首次生效：登记本档全部礼包项，立即发 ON_ACTIVATE 的 */
    public function onActivate(object $m): void
    {
        $plan = $this->plans->plan((int) $m->plan_id);
        foreach ($this->plans->giftItems($plan->gift_bundle_id !== null ? (int) $plan->gift_bundle_id : null) as $item) {
            $this->register($m, $item, (int) $item->amount);
        }
        $this->releaseDue((int) $m->id);
    }

    /**
     * 升级：只补差额。X1（R2 P1-9）：
     *   - 按「同类」（类型 + 计量项 / 版本 / 钱包）汇总：新档同类合计 − 已发同类合计，差额依次分给新档的同类项（不再每项各减一次已发，避免重复扣减）；
     *   - 差额登记用新的项编码 {item_code}@{plan_code}（唯一键是 主体 + 角色 + 项编码，用原编码会和已发项撞键被忽略，补差发不出去）。
     */
    public function onUpgrade(object $m, object $newPlan): void
    {
        $granted = DB::table('pt_gift_grants')->where('subject_id', $m->subject_id)->where('role_type_id', $m->role_type_id)->whereNotIn('status', ['VOID'])->get();
        $groups = [];
        foreach ($this->plans->giftItems($newPlan->gift_bundle_id !== null ? (int) $newPlan->gift_bundle_id : null) as $item) {
            $groups[$this->kindKey((string) $item->item_type, (array) $item)][] = $item;
        }
        foreach ($groups as $kind => $items) {
            $already = (int) $granted->filter(fn ($g) => $this->kindKey((string) $g->item_type, Clock::decode($g->item)) === $kind)->sum('amount');
            $remaining = (int) array_sum(array_map(fn ($i) => (int) $i->amount, $items)) - $already;
            foreach ($items as $item) {
                if ($remaining <= 0) {
                    break;
                }
                $give = min((int) $item->amount, $remaining);
                $remaining -= $give;
                $this->register($m, $item, $give, mb_substr((string) $item->item_code.'@'.(string) $newPlan->code, 0, 32));
            }
        }
        $this->releaseDue((int) $m->id);
    }

    /** 礼包项的「同类」键：类型 + 计量项 / 版本 / 钱包（快照里的字段名与礼包项一致） */
    private function kindKey(string $type, array $item): string
    {
        return $type.'|'.match ($type) {
            'METER_PACK' => (string) ($item['meter_key'] ?? ''),
            'EDITION_MONTHS' => (string) ($item['edition_code'] ?? ''),
            'TYPED_WALLET_GIFT' => (string) ($item['wallet_code'] ?? ''),
            default => '',
        };
    }

    /** 首次续费：放出 ON_FIRST_RENEW 的项 */
    public function onFirstRenew(object $m): void
    {
        DB::table('pt_gift_grants')->where('membership_id', $m->id)->where('status', 'PENDING')->whereNull('release_at')
            ->update(['release_at' => now(), 'updated_at' => now()]);
        $this->releaseDue((int) $m->id);
    }

    /** 发到期的 PENDING 项（AFTER_DAYS 期间被暂停 / 冻结的作废，P1 §3.5） */
    public function releaseDue(?int $membershipId = null): int
    {
        $n = 0;
        $q = DB::table('pt_gift_grants')->whereIn('status', ['PENDING', 'FAILED'])->whereNotNull('release_at')->where('release_at', '<=', now());
        if ($membershipId !== null) {
            $q->where('membership_id', $membershipId);
        }
        foreach ($q->orderBy('id')->limit(200)->get() as $g) {
            $m = DB::table('pt_memberships')->where('id', $g->membership_id)->first();
            if ($m === null || ! in_array($m->status, Rules::ENTITLED, true) || in_array('PLATFORM_FROZEN', Clock::decode($m->hold_flags), true)) {
                if ($m === null || ! in_array($m->status, ['ACTIVE', 'GRACE'], true)) {
                    DB::table('pt_gift_grants')->where('id', $g->id)->update(['status' => 'VOID', 'error' => '发放时身份不在生效状态', 'updated_at' => now()]);
                }

                continue;
            }
            if ($this->grant($g, $m)) {
                $n++;
            }
        }

        return $n;
    }

    /** 退出时收回（义务结算步骤 CLAWBACK_GIFTS 调） @return array<string, mixed> */
    public function clawback(int $membershipId): array
    {
        $result = ['revoked' => 0, 'voided' => 0, 'unsupported' => 0];
        $m = DB::table('pt_memberships')->where('id', $membershipId)->first();
        DB::table('pt_gift_grants')->where('membership_id', $membershipId)->where('status', 'PENDING')
            ->update(['status' => 'VOID', 'updated_at' => now()]);
        $result['voided'] = (int) DB::table('pt_gift_grants')->where('membership_id', $membershipId)->where('status', 'VOID')->count();
        foreach (DB::table('pt_gift_grants')->where('membership_id', $membershipId)->where('status', 'GRANTED')->get() as $g) {
            $item = Clock::decode($g->item);
            if (($item['clawback'] ?? 'UNUSED') !== 'UNUSED' || $g->billing_ref === null || $m === null || $m->company_id === null) {
                continue;
            }
            try {
                if ($g->item_type === 'EDITION_MONTHS') {
                    // 已生效的套餐月数不收回；只有发成「套餐券」的才作废未用的券
                    if (($item['result_kind'] ?? '') === 'COUPON') {
                        $this->billing->deleteCoupon((int) $m->company_id, (string) $g->billing_ref);
                    } else {
                        continue;
                    }
                } else {
                    $this->billing->revokeGift((int) $m->company_id, (string) $g->billing_ref, 'gift-revoke:'.$g->id);
                }
                DB::table('pt_gift_grants')->where('id', $g->id)->update(['status' => 'CLAWED_BACK', 'clawed_back_at' => now(), 'updated_at' => now()]);
                $result['revoked']++;
            } catch (PartnerException $e) {
                if ($e->errorCode === 'UPSTREAM_NOT_SUPPORTED') {
                    // billing 还没有收回接口：记下来，不阻塞退出（交接单已提给 H）
                    DB::table('pt_gift_grants')->where('id', $g->id)->update(['error' => '收回暂不支持：'.$e->getMessage(), 'updated_at' => now()]);
                    $result['unsupported']++;

                    continue;
                }
                throw $e;
            }
        }

        return $result;
    }

    /** 补偿队列里重发一项 */
    public function retry(int $grantId): void
    {
        $g = DB::table('pt_gift_grants')->where('id', $grantId)->first();
        $m = $g ? DB::table('pt_memberships')->where('id', $g->membership_id)->first() : null;
        if ($g === null || $m === null || ! in_array($g->status, ['PENDING', 'FAILED'], true)) {
            return;
        }
        if (! $this->grant($g, $m, true)) {
            throw new \RuntimeException('礼包发放仍失败：'.$grantId);
        }
    }

    // ---------------------------------------------------------------- 内部

    private function register(object $m, object $item, int $amount, ?string $code = null): void
    {
        $releaseAt = match ((string) $item->release_timing) {
            'AFTER_DAYS' => Clock::now()->addDays((int) ($item->release_after_days ?? 0)),
            'ON_FIRST_RENEW' => null,
            default => Clock::now(),
        };
        DB::table('pt_gift_grants')->insertOrIgnore([
            'subject_id' => $m->subject_id,
            'role_type_id' => $m->role_type_id,
            'membership_id' => $m->id,
            'item_code' => $code ?? (string) $item->item_code,
            'item_type' => (string) $item->item_type,
            'amount' => $amount,
            'item' => json_encode((array) $item, JSON_UNESCAPED_UNICODE),
            'status' => 'PENDING',
            'release_at' => $releaseAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function grant(object $g, object $m, bool $rethrow = false): bool
    {
        if ($m->company_id === null) {
            DB::table('pt_gift_grants')->where('id', $g->id)->update(['status' => 'VOID', 'error' => '自然人主体没有租户', 'updated_at' => now()]);

            return false;
        }
        $item = Clock::decode($g->item);
        $payload = ['item_code' => $g->item_code, 'type' => $g->item_type, 'source' => 'PARTNER_GIFT', 'source_ref' => 'membership:'.$m->id];
        $payload += match ((string) $g->item_type) {
            'METER_PACK' => ['meter' => $item['meter_key'] ?? null, 'amount' => (int) $g->amount, 'validity_days' => $item['validity_days'] ?? 365],
            'GIFT_CASH' => ['amount_cents' => (int) $g->amount, 'validity_days' => $item['validity_days'] ?? null],
            'TYPED_WALLET_GIFT' => ['wallet_code' => $item['wallet_code'] ?? null, 'amount_cents' => (int) $g->amount],
            'EDITION_MONTHS' => ['edition_code' => $item['edition_code'] ?? null, 'months' => (int) $g->amount, 'validity_days' => $item['validity_days'] ?? 365, 'voucher_validity_days' => $item['validity_days'] ?? 365],
            default => [],
        };
        try {
            // H.md：一项一张礼包单（幂等键 ptgift:{grant_id}）。返回 items[0].ref / kind：
            // kind=COUPON 时 ref 是套餐券 id（收回 DELETE /coupons/{ref}），其余 ref = 幂等键@序号（POST /gifts/{ref}/revoke）
            $idem = 'ptgift:'.$g->id;
            $data = $this->billing->gifts((int) $m->company_id, $idem, [$payload]);
            $first = $data['items'][0] ?? null;
            $ref = is_array($first) && ! empty($first['ref']) ? (string) $first['ref'] : $idem.'@0';
            $item['result_kind'] = is_array($first) ? ($first['kind'] ?? $first['result'] ?? null) : null;
            DB::table('pt_gift_grants')->where('id', $g->id)->update([
                'status' => 'GRANTED', 'billing_ref' => $ref !== null ? (string) $ref : null, 'item' => json_encode($item, JSON_UNESCAPED_UNICODE),
                'granted_at' => now(), 'error' => null, 'updated_at' => now(),
            ]);

            return true;
        } catch (Throwable $e) {
            DB::table('pt_gift_grants')->where('id', $g->id)->update(['status' => 'FAILED', 'error' => mb_substr($e->getMessage(), 0, 255), 'updated_at' => now()]);
            $this->outbox->enqueue('GIFT_GRANT', 'gift:'.$g->id, ['grant_id' => (int) $g->id], 300);
            if ($rethrow) {
                throw $e;
            }

            return false;
        }
    }
}
