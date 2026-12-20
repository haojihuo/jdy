<?php

namespace App\Billing\Partner;

use App\Billing\Catalog;
use App\Billing\CompanyRegistry;
use App\Billing\SubscriptionService;
use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 入驻礼包与套餐券（product/13 H6；P1 §3.5）。礼包里各项都走 billing 已有能力：
 *   METER_PACK         计量项赠送 → pack_instances（source=PARTNER_GIFT），默认 12 个月
 *   GIFT_CASH          赠送金 → 记账（借 调账 贷 企业赠送金）+ gift_lots（可设过期）
 *   TYPED_WALLET_GIFT  某类钱包的赠送子余额（借 调账 贷 TYPED_GIFT），钱包类型要允许赠送
 *   EDITION_MONTHS     企业套餐 N 个月：当前免费版 → 指派该版本 N 个月（source=PARTNER_GIFT，段价值 0）；
 *                      当前就是该版本（付费、非试用）→ 到期日顺延 N 个月；其他 → 发套餐券（续费 / 新购 / 升级该版本时抵 N 个月）
 * 幂等：同一个 idempotency_key 只发一次，重放返回第一次的结果。收回（退出时）：未用的资源包当场到期、赠送金批次当场过期扣回、
 * 类型化钱包赠送部分扣回（最多扣到 0）、未用的套餐券作废；已生效的套餐月数不收回。
 */
class GiftService
{
    public const ITEM_TYPES = ['METER_PACK', 'GIFT_CASH', 'TYPED_WALLET_GIFT', 'EDITION_MONTHS'];

    public function __construct(
        private readonly Catalog $catalog,
        private readonly WalletService $wallets,
        private readonly TypedWalletService $typed,
        private readonly SubscriptionService $subscriptions,
        private readonly CompanyRegistry $companies,
    ) {}

    /**
     * @param  array<string, mixed>  $in  company_id, idempotency_key, source_ref?, operator_id?, items[]
     * @return array{gift_id:int, idempotency_key:string, items:list<array<string,mixed>>, duplicate:bool, subscription_changed:bool}
     */
    public function grant(array $in): array
    {
        $cid = (int) $in['company_id'];
        $idem = (string) $in['idempotency_key'];
        $existing = DB::table('billing_gifts')->where('idempotency_key', $idem)->first();
        if ($existing !== null) {
            return $this->replay($existing, $cid);
        }
        $items = array_values((array) $in['items']);
        foreach ($items as $i => $it) {
            $this->validateItem($i, $it);
        }
        $sourceRef = isset($in['source_ref']) ? mb_substr((string) $in['source_ref'], 0, 64) : null;
        $operator = (int) ($in['operator_id'] ?? 0);
        $changed = false;
        try {
            $id = DB::transaction(function () use ($cid, $idem, $items, $sourceRef, $operator, &$changed) {
                $results = [];
                foreach ($items as $i => $it) {
                    $results[] = self::withRef($idem, $it, $this->grantItem($cid, $idem, $i, $it, $sourceRef, $operator, $changed));
                }

                return DB::table('billing_gifts')->insertGetId([
                    'idempotency_key' => $idem, 'company_id' => $cid, 'source_ref' => $sourceRef,
                    'items' => json_encode($items, JSON_UNESCAPED_UNICODE), 'result' => json_encode($results, JSON_UNESCAPED_UNICODE),
                    'status' => 'ACTIVE', 'operator_id' => $operator, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 3);
        } catch (QueryException $e) {
            $again = DB::table('billing_gifts')->where('idempotency_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }

            return $this->replay($again, $cid);
        }
        $row = DB::table('billing_gifts')->where('id', $id)->first();

        return ['gift_id' => (int) $row->id, 'idempotency_key' => $idem, 'items' => json_decode((string) $row->result, true), 'duplicate' => false, 'subscription_changed' => $changed];
    }

    /**
     * 给每项结果补 ref / kind / item_code（A 包按项收回）：
     *  kind = PACK | GIFT_CASH | TYPED_GIFT | EDITION（已直接开通 / 顺延）| COUPON | SKIPPED
     *  ref  = COUPON 时是套餐券 id（收回用 DELETE /coupons/{id}）；其他是「礼包幂等键@序号」（收回用 POST /gifts/{ref}/revoke）
     *
     * @param  array<string, mixed>  $it
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private static function withRef(string $idem, array $it, array $r): array
    {
        $kind = match ($r['type']) {
            'METER_PACK' => 'PACK',
            'GIFT_CASH' => 'GIFT_CASH',
            'TYPED_WALLET_GIFT' => 'TYPED_GIFT',
            default => match ($r['result'] ?? '') {
                'COUPON' => 'COUPON',
                'SKIPPED' => 'SKIPPED',
                default => 'EDITION',
            },
        };
        $ref = $kind === 'COUPON' ? (string) ($r['coupon']['id'] ?? '') : $idem.self::REF_SEP.$r['index'];

        return $r + ['kind' => $kind, 'ref' => $ref, 'item_code' => isset($it['item_code']) ? (string) $it['item_code'] : null];
    }

    /** 礼包项引用的分隔符：{礼包幂等键}@{序号} */
    public const REF_SEP = '@';

    private function replay(object $row, int $cid): array
    {
        if ((int) $row->company_id !== $cid) {
            throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经用于另一家企业的礼包');
        }

        return ['gift_id' => (int) $row->id, 'idempotency_key' => $row->idempotency_key, 'items' => json_decode((string) $row->result, true), 'duplicate' => true, 'subscription_changed' => false];
    }

    private function validateItem(int $i, mixed $it): void
    {
        $bad = fn (string $msg) => BillingException::invalid('INVALID_GIFT_ITEM', '第 '.($i + 1).' 项：'.$msg);
        if (! is_array($it) || ! in_array(strtoupper((string) ($it['type'] ?? '')), self::ITEM_TYPES, true)) {
            throw $bad('type 只能是 '.implode(' / ', self::ITEM_TYPES));
        }
        $type = strtoupper((string) $it['type']);
        switch ($type) {
            case 'METER_PACK':
                $m = $this->catalog->meterOrFail((string) ($it['meter_key'] ?? $it['meter'] ?? ''));
                if (! in_array($m->type, ['FLOW', 'STOCK'], true) || (int) ($it['amount'] ?? 0) <= 0) {
                    throw $bad('只能赠送月度用量或存量类计量项，数量要大于 0');
                }
                break;
            case 'GIFT_CASH':
            case 'TYPED_WALLET_GIFT':
                if ((int) ($it['amount_cents'] ?? 0) <= 0) {
                    throw $bad('amount_cents 要大于 0');
                }
                if ($type === 'TYPED_WALLET_GIFT') {
                    $t = $this->typed->typeOrFail((string) ($it['wallet_code'] ?? ''), true);
                    if (! TypedWalletService::rule($t, 'allow_gift', false)) {
                        throw $bad($t->name.'不允许赠送');
                    }
                }
                break;
            case 'EDITION_MONTHS':
                $e = $this->catalog->editionOrFail(strtoupper((string) ($it['edition_code'] ?? '')));
                if (! $e->sellable || (int) ($it['months'] ?? 0) <= 0 || (int) $it['months'] > 36) {
                    throw $bad('只能赠送对外售卖的版本，月数 1–36');
                }
                break;
        }
    }

    /** @return array<string, mixed> */
    private function grantItem(int $cid, string $idem, int $i, array $it, ?string $sourceRef, int $operator, bool &$changed): array
    {
        $type = strtoupper((string) $it['type']);
        $validity = max(1, (int) ($it['validity_days'] ?? $it['voucher_validity_days'] ?? 365));
        $base = ['index' => $i, 'type' => $type];
        switch ($type) {
            case 'METER_PACK':
                $m = $this->catalog->meterOrFail((string) ($it['meter_key'] ?? $it['meter']));
                $pid = DB::table('pack_instances')->insertGetId([
                    'company_id' => $cid, 'pack_code' => null, 'meter_key' => $m->key, 'total' => (int) $it['amount'], 'used' => 0,
                    'source' => 'PARTNER_GIFT', 'starts_at' => now(), 'expires_at' => now()->addDays($validity),
                    'remark' => mb_substr('伙伴礼包 '.($sourceRef ?? ''), 0, 255), 'created_by' => $operator, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return $base + ['billing_ref' => 'pack:'.$pid, 'meter_key' => $m->key, 'amount' => (int) $it['amount'], 'expires_at' => now()->addDays($validity)->toIso8601String()];

            case 'GIFT_CASH':
                $amt = (int) $it['amount_cents'];
                $no = 'GF'.substr(sha1($idem.':'.$i), 0, 20);
                $this->wallets->post($cid, 'PARTNER_GIFT', $no, 'partner-gift:'.$idem.':'.$i, [
                    [Accounts::ADJUSTMENT, 'D', $amt], [Accounts::GIFT, 'C', $amt],
                ], '伙伴礼包赠送金', $operator);
                $expires = isset($it['validity_days']) ? now()->addDays($validity) : null;
                if ($expires !== null) {
                    $this->wallets->addGiftLot($cid, $no, $amt, $expires);
                }

                return $base + ['billing_ref' => 'gift:'.$no, 'amount_cents' => $amt, 'expires_at' => $expires?->toIso8601String()];

            case 'TYPED_WALLET_GIFT':
                $amt = (int) $it['amount_cents'];
                $code = strtoupper((string) $it['wallet_code']);
                $this->wallets->post($cid, 'PARTNER_GIFT', 'TG'.substr(sha1($idem.':'.$i), 0, 20), 'partner-gift:'.$idem.':'.$i, [
                    [Accounts::ADJUSTMENT, 'D', $amt], [Accounts::TYPED_GIFT, 'C', $amt, $code],
                ], '伙伴礼包：钱包赠送', $operator);

                return $base + ['billing_ref' => 'typed-gift:'.$code, 'wallet_code' => $code, 'amount_cents' => $amt];

            default: // EDITION_MONTHS
                $edition = $this->catalog->editionOrFail(strtoupper((string) $it['edition_code']));
                $months = (int) $it['months'];

                return $base + $this->editionMonths($cid, $edition, $months, $idem, $i, $sourceRef, $validity, $operator, $changed);
        }
    }

    /** @return array<string, mixed> */
    private function editionMonths(int $cid, object $edition, int $months, string $idem, int $i, ?string $sourceRef, int $validity, int $operator, bool &$changed): array
    {
        if ($this->companies->isPlatform($cid) || $this->companies->isBridge($cid)) {
            return ['result' => 'SKIPPED', 'billing_ref' => null, 'message' => '平台 / 身份桥企业不计费'];
        }
        $this->subscriptions->current($cid);
        $sub = DB::table('subscriptions')->where('company_id', $cid)->lockForUpdate()->first();
        $grace = (int) config('billing.grace_days');
        if (in_array($sub->edition_code, ['INTERNAL', 'SANDBOX'], true)) {
            return ['result' => 'SKIPPED', 'billing_ref' => null, 'message' => '内部无限版 / 沙箱企业不需要'];
        }
        if ($sub->edition_code === 'FREE' && ! $sub->is_trial) {
            $expires = now()->addMonthsNoOverflow($months);
            $this->subscriptions->apply($sub, [
                'edition_code' => $edition->code, 'edition_version' => (int) $edition->version, 'cycle' => 'MONTH',
                'status' => 'ACTIVE', 'is_trial' => false, 'started_at' => now(), 'expires_at' => $expires,
                'grace_ends_at' => $expires->copy()->addDays($grace), 'source' => 'PARTNER_GIFT',
            ], 'PARTNER_GIFT', null, $operator, '伙伴礼包：赠送'.$edition->name.' '.$months.' 个月');
            $changed = true;

            return ['result' => 'ASSIGNED', 'billing_ref' => 'subscription:'.$cid, 'edition_code' => $edition->code, 'expires_at' => $expires->toIso8601String()];
        }
        if ($sub->edition_code === $edition->code && ! $sub->is_trial && $sub->expires_at !== null) {
            $expires = Carbon::parse($sub->expires_at)->addMonthsNoOverflow($months);
            // 只顺延到期日；来源、已付时间段、待生效的降级都保持不变
            $this->subscriptions->apply($sub, [
                'expires_at' => $expires, 'grace_ends_at' => $expires->copy()->addDays($grace), 'status' => 'ACTIVE',
                'pending_edition_code' => $sub->pending_edition_code, 'pending_cycle' => $sub->pending_cycle,
                'pending_months' => (int) $sub->pending_months, 'pending_order_no' => $sub->pending_order_no,
            ], 'PARTNER_GIFT_EXTEND', null, $operator, '伙伴礼包：顺延 '.$months.' 个月');
            $changed = true;

            return ['result' => 'EXTENDED', 'billing_ref' => 'subscription:'.$cid, 'edition_code' => $edition->code, 'expires_at' => $expires->toIso8601String()];
        }
        $coupon = $this->issueCoupon($cid, $edition->code, $months, $sourceRef, 'gift:'.$idem.':'.$i, $validity);

        return ['result' => 'COUPON', 'billing_ref' => 'coupon:'.$coupon['id'], 'coupon' => $coupon];
    }

    /** @return array<string, mixed> */
    public function issueCoupon(int $cid, string $editionCode, int $months, ?string $sourceRef, ?string $idem, int $validityDays = 365): array
    {
        $edition = $this->catalog->editionOrFail(strtoupper($editionCode));
        if (! $edition->sellable || $months <= 0 || $months > 36) {
            throw BillingException::invalid('INVALID_COUPON', '只能给对外售卖的版本发券，月数 1–36');
        }
        if ($idem !== null) {
            $ex = DB::table('edition_coupons')->where('idempotency_key', $idem)->first();
            if ($ex !== null) {
                if ((int) $ex->company_id !== $cid) {
                    throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经用于另一家企业');
                }

                return self::presentCoupon($ex) + ['duplicate' => true];
            }
        }
        $id = DB::table('edition_coupons')->insertGetId([
            'company_id' => $cid, 'edition_code' => $edition->code, 'months' => $months, 'source_ref' => $sourceRef,
            'idempotency_key' => $idem, 'expires_at' => now()->addDays(max(1, $validityDays)), 'status' => 'ACTIVE',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return self::presentCoupon(DB::table('edition_coupons')->where('id', $id)->first()) + ['duplicate' => false];
    }

    /** 收回未用的券；已用的 409 */
    public function revokeCoupon(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $c = DB::table('edition_coupons')->where('id', $id)->lockForUpdate()->first();
            if ($c === null) {
                throw BillingException::notFound('套餐券不存在');
            }
            if ($c->status === 'USED') {
                throw BillingException::conflict('STATE_CONFLICT', '套餐券已经用过，不能收回', ['state' => 'USED', 'allowed' => ['ACTIVE']]);
            }
            if ($c->status === 'ACTIVE') {
                DB::table('edition_coupons')->where('id', $id)->update(['status' => 'REVOKED', 'revoked_at' => now(), 'updated_at' => now()]);
            }

            return self::presentCoupon(DB::table('edition_coupons')->where('id', $id)->first());
        });
    }

    /**
     * 收回一个礼包里还没用掉的部分（伙伴退出时）。幂等：收回过的直接返回上次结果。
     *
     * @return array<string, mixed>
     */
    /**
     * 收回礼包未用部分。$key = 礼包幂等键（整包收回）或 {幂等键}@{序号}（只收回这一项，A 包用 items[].ref）。
     * 资源包：未过期的立即到期；赠送金：有批次的按批次过期，没有的按发放额扣回（最多扣到 0）；钱包赠送同理；
     * 套餐券：未用的作废；已生效的版本月数不收回（P1 §3.5）。每项只收回一次，重复调用返回 duplicate。
     *
     * @return array<string, mixed>
     */
    public function revoke(string $key, int $operator): array
    {
        $only = null;
        $idem = $key;
        $pos = strrpos($key, self::REF_SEP);
        if ($pos !== false && ctype_digit(substr($key, $pos + 1))) {
            $idem = substr($key, 0, $pos);
            $only = (int) substr($key, $pos + 1);
        }

        return DB::transaction(function () use ($idem, $only, $operator, $key) {
            $g = DB::table('billing_gifts')->where('idempotency_key', $idem)->lockForUpdate()->first();
            if ($g === null) {
                throw BillingException::notFound('礼包不存在');
            }
            $results = json_decode((string) $g->result, true) ?: [];
            if ($only !== null && ! isset($results[$only])) {
                throw BillingException::notFound('礼包里没有这一项');
            }
            // 已收回的项（按序号）
            $done = [];
            foreach (json_decode((string) ($g->revoke_result ?? ''), true) ?: [] as $d) {
                $done[(int) ($d['index'] ?? -1)] = $d;
            }
            $targets = $only !== null ? [$only] : array_keys($results);
            $out = [];
            $fresh = false;
            foreach ($targets as $i) {
                if (isset($done[$i])) {
                    $out[] = $done[$i];

                    continue;
                }
                $done[$i] = $this->revokeItem((int) $g->company_id, $idem, $results[$i], $operator);
                $out[] = $done[$i];
                $fresh = true;
            }
            ksort($done);
            $all = count($done) >= count($results);
            if ($fresh) {
                DB::table('billing_gifts')->where('id', $g->id)->update([
                    'status' => $all ? 'REVOKED' : 'PARTIAL', 'revoke_result' => json_encode(array_values($done), JSON_UNESCAPED_UNICODE),
                    'revoked_at' => now(), 'updated_at' => now(),
                ]);
            }

            return ['idempotency_key' => $idem, 'ref' => $key, 'items' => $out, 'duplicate' => ! $fresh, 'status' => $all ? 'REVOKED' : 'PARTIAL'];
        });
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function revokeItem(int $cid, string $idem, array $r, int $operator): array
    {
        $ref = (string) ($r['billing_ref'] ?? '');
        $done = ['index' => $r['index'] ?? null, 'type' => $r['type'] ?? null, 'billing_ref' => $ref, 'ref' => $r['ref'] ?? null];
        if (str_starts_with($ref, 'pack:')) {
            $pid = (int) substr($ref, 5);
            $p = DB::table('pack_instances')->where('id', $pid)->first();
            $done['revoked'] = $p ? max(0, (int) $p->total - (int) $p->used) : 0;
            DB::table('pack_instances')->where('id', $pid)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->update(['expires_at' => now(), 'remark' => '伙伴礼包收回', 'updated_at' => now()]);
        } elseif (str_starts_with($ref, 'gift:')) {
            $no = substr($ref, 5);
            $lot = DB::table('gift_lots')->where('company_id', $cid)->where('source_no', $no)->whereNull('expired_at')->first();
            if ($lot !== null) {
                DB::table('gift_lots')->where('id', $lot->id)->update(['expires_at' => now()->subSecond(), 'updated_at' => now()]);
                $done['revoked_cents'] = $this->wallets->expireGifts($cid);
            } else {
                // 没设有效期的赠送金：按发放额扣回，最多扣到 0
                $w = $this->wallets->lock($cid);
                $take = min((int) ($r['amount_cents'] ?? 0), (int) $w->gift_cents);
                if ($take > 0) {
                    $this->wallets->post($cid, 'PARTNER_GIFT_REVOKE', $no, 'partner-gift-revoke:'.$idem.':'.$ref, [
                        [Accounts::GIFT, 'D', $take], [Accounts::ADJUSTMENT, 'C', $take],
                    ], '伙伴礼包收回', $operator);
                }
                $done['revoked_cents'] = $take;
            }
        } elseif (str_starts_with($ref, 'typed-gift:')) {
            $code = substr($ref, 11);
            $this->wallets->lock($cid);
            $w = $this->wallets->lockTyped($cid, $code);
            $take = min((int) ($r['amount_cents'] ?? 0), (int) $w->gift_cents);
            if ($take > 0) {
                $this->wallets->post($cid, 'PARTNER_GIFT_REVOKE', null, 'partner-gift-revoke:'.$idem.':'.$ref.':'.($r['index'] ?? ''), [
                    [Accounts::TYPED_GIFT, 'D', $take, $code], [Accounts::ADJUSTMENT, 'C', $take],
                ], '伙伴礼包收回', $operator);
            }
            $done['revoked_cents'] = $take;
        } elseif (str_starts_with($ref, 'coupon:')) {
            $c = DB::table('edition_coupons')->where('id', (int) substr($ref, 7))->lockForUpdate()->first();
            if ($c !== null && $c->status === 'ACTIVE') {
                DB::table('edition_coupons')->where('id', $c->id)->update(['status' => 'REVOKED', 'revoked_at' => now(), 'updated_at' => now()]);
                $done['revoked'] = true;
            } else {
                $done['revoked'] = false;
            }
        } else {
            // 已生效的套餐月数不收回（属于体验，P1 §3.5）
            $done['revoked'] = false;
        }

        return $done;
    }

    /** @return array<string, mixed> */
    public static function presentCoupon(object $c): array
    {
        $expired = $c->status === 'ACTIVE' && $c->expires_at !== null && Carbon::parse($c->expires_at)->lte(now());

        return [
            'id' => (int) $c->id,
            'company_id' => (int) $c->company_id,
            'edition_code' => $c->edition_code,
            'months' => (int) $c->months,
            'source_ref' => $c->source_ref,
            'status' => $expired ? 'EXPIRED' : $c->status,
            'expires_at' => $c->expires_at ? Carbon::parse($c->expires_at)->toIso8601String() : null,
            'used_order_no' => $c->used_order_no,
            'used_at' => $c->used_at ? Carbon::parse($c->used_at)->toIso8601String() : null,
        ];
    }
}
