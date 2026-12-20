<?php

namespace App\Billing;

use App\Billing\Points\PointEvents;
use App\Billing\Points\PointPrices;
use App\Billing\Points\PointsMode;
use App\Billing\Points\PointsTopup;
use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 用量账本（§5.2）：预留、记用量、释放、并发槽、存量上报。
 *
 * FLOW 扣减顺序：本月套餐额度 → 资源包 / 赠送（先到期先用）→ 余额续用（按单价记应付微元，billing:settle 每分钟
 * 按「赠送金 → 现金」从钱包扣整分，余数结转）。
 *
 * 锁：同一企业同一计量项同一月份的 usage_monthly 行 SELECT ... FOR UPDATE，预留 / 记用量在它上面串行；
 * 资源包行、钱包行在它之后再锁（固定顺序：月度行 → 资源包 → 钱包，不会互相等成死锁）。
 * 幂等：usage_ledger、reservations 都按 (company_id, idempotency_key) 唯一，重复请求返回第一次的结果。
 */
class UsageService
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly EntitlementService $entitlements,
        private readonly CompanyRegistry $companies,
        private readonly WalletService $wallets,
        private readonly AlertService $alerts,
    ) {}

    /** 用量小数精度：万分之一 */
    public const UNIT = 10000;

    /** '1.2345' → 12345（不经过浮点；多于 4 位小数的部分截掉） */
    public static function units(mixed $qty): int
    {
        $s = is_string($qty) ? trim($qty) : (is_int($qty) ? (string) $qty : rtrim(rtrim(sprintf('%.4F', (float) $qty), '0'), '.'));
        if (! preg_match('/^(\d+)(?:\.(\d*))?$/', $s, $mm)) {
            return 0;
        }

        return (int) $mm[1] * self::UNIT + (int) str_pad(substr($mm[2] ?? '', 0, 4), 4, '0');
    }

    public static function unitsToString(int $units): string
    {
        $frac = $units % self::UNIT;

        return $frac === 0 ? (string) intdiv($units, self::UNIT) : rtrim(intdiv($units, self::UNIT).'.'.str_pad((string) $frac, 4, '0', STR_PAD_LEFT), '0');
    }

    /** 一个动作折多少点（万分之一点）：单位数 × 每单位点数，不低于起步点数，加上超长加点 */
    public static function pointUnits(object $price, string $actionUnits, int $chars = 0): int
    {
        if (! $price->billable) {
            return 0;
        }
        $u = self::units($actionUnits) * (int) $price->points;
        $u = max($u, (int) $price->min_points * self::UNIT);

        return $u + PointPrices::cost($price, 0, $chars)['extra'] * self::UNIT;
    }

    /** 预留 / 检查用：小数向上取整 */
    public static function ceilQty(mixed $qty): int
    {
        $u = self::units($qty);

        return intdiv($u + self::UNIT - 1, self::UNIT);
    }

    private function flowMeter(string $key): object
    {
        $m = $this->catalog->meterOrFail($key);
        if ($m->type !== 'FLOW') {
            throw BillingException::invalid('METER_NOT_FLOW', '只有月度用量类（FLOW）计量项能预留 / 记用量', ['meter' => $key, 'type' => $m->type]);
        }

        return $m;
    }

    private function lockMonthly(int $companyId, string $meterKey, string $month): object
    {
        // 先直接锁；行不存在才插（已存在时 INSERT IGNORE 会先拿共享锁，多个事务再升级排他锁就死锁）
        $row = DB::table('usage_monthly')->where('company_id', $companyId)->where('meter_key', $meterKey)->where('month', $month)->lockForUpdate()->first();
        if ($row !== null) {
            return $row;
        }
        DB::table('usage_monthly')->insertOrIgnore([
            'company_id' => $companyId, 'meter_key' => $meterKey, 'month' => $month,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('usage_monthly')->where('company_id', $companyId)->where('meter_key', $meterKey)->where('month', $month)->lockForUpdate()->first();
    }

    /**
     * 现在还能用多少（不含续用）。
     *
     * @return array{limit:int, plan_remaining:int, pack_remaining:int, free:int}
     */
    private function room(array $ctx, object $monthly, string $meterKey): array
    {
        $limit = $this->entitlements->planLimit($ctx, $meterKey);
        $planRemain = $limit === -1 ? PHP_INT_MAX : max(0, $limit - (int) $monthly->plan_used);
        $packRemain = $ctx['exempt'] ? 0 : $this->entitlements->packRemaining($ctx['company_id'], $meterKey);
        $free = $limit === -1 ? PHP_INT_MAX : $planRemain + $packRemain - (int) $monthly->reserved - $this->entitlements->carriedReserved($ctx['company_id'], $meterKey);

        return ['limit' => $limit, 'plan_remaining' => $planRemain, 'pack_remaining' => $packRemain, 'free' => $free];
    }

    /**
     * 不够时：能续用且余额够 → 放行，返回这次要预占的微元；否则抛对应的 402。
     * 复核 P2-5：余额判断在钱包行锁里做（调用方已经在事务里、已锁了月度行和资源包，锁顺序不变），
     * 可用余额已经扣掉了别的预留预占的钱，所以并发的两笔不会同时拿到同一份余额。
     */
    private function admitShortfall(array $ctx, object $m, int $short, int $limit, int $planUsed, int $need): int
    {
        if ($this->entitlements->canOverage($ctx, $m) || $this->entitlements->overageSuspended($ctx)) {
            $micros = $short * (int) $m->unit_price_micros;
            $needCents = intdiv($micros + Accounts::MICROS_PER_CENT - 1, Accounts::MICROS_PER_CENT);
            $wallet = $this->wallets->lock($ctx['company_id']);
            $balance = EntitlementService::spendableFromWallet($wallet);
            if ($this->entitlements->canOverage($ctx, $m) && $balance >= $needCents) {
                return $micros;
            }
            throw BillingException::insufficientBalance($needCents, $balance);
        }
        throw BillingException::quotaExceeded($this->entitlements->quotaData($ctx, $m, $limit, $planUsed, $need));
    }

    /** 预占 / 退回预占（调用方在事务里；会锁钱包行） */
    private function adjustHold(int $companyId, int $deltaMicros): void
    {
        if ($deltaMicros === 0) {
            return;
        }
        $w = $this->wallets->lock($companyId);
        DB::table('wallets')->where('id', $w->id)->update([
            'overage_held_micros' => max(0, (int) $w->overage_held_micros + $deltaMicros),
            'updated_at' => now(),
        ]);
    }

    /**
     * 同一个 idempotency_key 再来：只有原预留还有效（ACTIVE 且没过期）、计量项和数量都一样，才当作重试返回原预留；
     * 已提交 / 已释放 / 已过期，或者内容不同，一律 409 IDEMPOTENCY_CONFLICT，调用方要换新键（复核 P1-5：
     * 原来不看状态直接返回旧预留，等于跳过了额度和余额检查）。
     */
    private function replayReservation(object $r, string $meterKey, int $qty): array
    {
        $active = $r->status === 'ACTIVE' && \Illuminate\Support\Carbon::parse($r->expires_at)->gt(now());
        if (! $active || $r->meter_key !== $meterKey || (int) $r->qty !== $qty) {
            throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个 idempotency_key 已经用过（预留已提交、释放、过期或内容不同），请换一个新键', [
                'reservation_id' => (int) $r->id, 'status' => $r->status, 'meter' => $r->meter_key, 'qty' => (int) $r->qty,
            ]);
        }

        return $this->reservationResult($r, true);
    }

    /**
     * 预留。点数模式（PointsMode）下：折成点数的老计量项（ocr_calls……）改冻结点数；$pt 给了动作（hold 接口）时按价目表算要冻结多少点，
     * 并把这一刻的价目锁进预留（价格锁定）。点数不够、开了自动续点时先买一个包再试一次（PointsTopup）。
     *
     * @param  array<string, mixed>  $pt  action, units, chars?, hold_points?, request_id?, description?, user_id?
     * @return array<string, mixed>
     */
    public function reserve(int $companyId, string $meterKey, int $qty, int $ttl, string $idem, string $service, array $attribution = [], array $pt = []): array
    {
        if (($action = PointsMode::translate($meterKey)) !== null) {
            $pt = ['action' => $action, 'units' => $qty, 'legacy_meter' => $meterKey] + $pt;
            $meterKey = PointsMode::METER;
        }
        if ($meterKey === PointsMode::METER && isset($pt['action'])) {
            $price = app(PointPrices::class)->currentOrFail((string) $pt['action']);
            $cost = PointPrices::cost($price, (float) $pt['units'], (int) ($pt['chars'] ?? 0));
            $qty = max($cost['points'], (int) ($pt['hold_points'] ?? 0));
            if ($qty <= 0) {
                throw BillingException::invalid('ACTION_IS_FREE', '这个动作不扣点，不用冻结', ['action' => $pt['action']]);
            }
            $pt['price'] = $price;
        }
        try {
            try {
                return $this->reserveCore($companyId, $meterKey, $qty, $ttl, $idem, $service, $attribution, $pt);
            } catch (BillingException $e) {
                if ($meterKey !== PointsMode::METER || $e->errorCode !== 'QUOTA_EXCEEDED' || ! app(PointsTopup::class)->attempt($companyId, $qty)) {
                    throw $e;
                }

                return $this->reserveCore($companyId, $meterKey, $qty, $ttl, $idem, $service, $attribution, $pt);
            }
        } catch (BillingException $e) {
            // 复测 L3：need 是「已用 + 冻结 + 这次」，另给 points = 这次要多少点，前端提示用它
            if ($meterKey === PointsMode::METER && $e->errorCode === 'QUOTA_EXCEEDED') {
                throw new BillingException($e->errorCode, $e->getMessage(), $e->status, ($e->data ?? []) + ['points' => $qty]);
            }
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function reserveCore(int $companyId, string $meterKey, int $qty, int $ttl, string $idem, string $service, array $attribution, array $pt): array
    {
        $m = $this->flowMeter($meterKey);
        $ctx = $this->entitlements->context($companyId);
        $month = EntitlementService::month();

        $existing = DB::table('reservations')->where('company_id', $companyId)->where('idempotency_key', $idem)->first();
        if ($existing !== null) {
            return $this->replayReservation($existing, $m->key, $qty);
        }

        try {
            $row = DB::transaction(function () use ($ctx, $m, $companyId, $meterKey, $qty, $ttl, $idem, $service, $month, $attribution, $pt) {
                $monthly = $this->lockMonthly($companyId, $meterKey, $month);
                $again = DB::table('reservations')->where('company_id', $companyId)->where('idempotency_key', $idem)->first();
                if ($again !== null) {
                    return $again;
                }
                $room = $this->room($ctx, $monthly, $meterKey);
                $hold = 0;
                if ($this->entitlements->enforced($ctx, $m) && $qty > $room['free']) {
                    $hold = $this->admitShortfall($ctx, $m, $qty - max(0, $room['free']), $room['limit'], (int) $monthly->plan_used, (int) $monthly->plan_used + (int) $monthly->reserved + $qty);
                }
                // 续用部分的钱先预占在钱包上（同一把钱包锁里），别的请求看到的可用余额就少了这么多
                $this->adjustHold($companyId, $hold);
                DB::table('usage_monthly')->where('id', $monthly->id)->update(['reserved' => (int) $monthly->reserved + $qty, 'updated_at' => now()]);
                $id = DB::table('reservations')->insertGetId([
                    'company_id' => $companyId, 'meter_key' => $meterKey, 'month' => $month, 'qty' => $qty,
                    'status' => 'ACTIVE', 'idempotency_key' => $idem, 'service' => $service,
                    'overage_hold_micros' => $hold,
                    // 计费归属改记（product/13 H7 / H8）：记在付款企业名下，同时记下原企业和委托单
                    'origin_company_id' => $attribution['origin_company_id'] ?? null,
                    'delegation_id' => $attribution['delegation_id'] ?? null,
                    'expires_at' => now()->addSeconds($ttl), 'created_at' => now(), 'updated_at' => now(),
                ] + (isset($pt['price']) ? [
                    'pt_action' => $pt['price']->action, 'pt_unit_points' => (int) $pt['price']->points, 'pt_price_id' => (int) $pt['price']->id,
                    'pt_units' => self::unitsToString(self::units($pt['units'])),
                    'pt_request_id' => isset($pt['request_id']) ? mb_substr((string) $pt['request_id'], 0, 128) : null,
                    'pt_description' => PointEvents::describe($pt['price'], $pt['price']->action, (float) $pt['units'], $pt['description'] ?? null),
                ] : []));
                if ($meterKey === PointsMode::METER) {
                    $after = DB::table('usage_monthly')->where('id', $monthly->id)->first();
                    $free = $this->room($ctx, $after, $meterKey)['free'];
                    PointEvents::record([
                        'company_id' => $companyId, 'user_id' => (int) ($pt['user_id'] ?? 0), 'kind' => 'HOLD',
                        'action' => $pt['price']->action ?? null, 'units' => isset($pt['units']) ? self::unitsToString(self::units($pt['units'])) : 0,
                        'held' => $qty, 'balance_after' => $free === PHP_INT_MAX ? null : $free, 'price_id' => isset($pt['price']) ? (int) $pt['price']->id : null,
                        'service' => $service, 'request_id' => $pt['request_id'] ?? null, 'ref_type' => $pt['ref_type'] ?? null, 'ref_id' => $pt['ref_id'] ?? null,
                        'reservation_id' => $id, 'origin_company_id' => $attribution['origin_company_id'] ?? null, 'delegation_id' => $attribution['delegation_id'] ?? null,
                        'description' => '冻结 '.$qty.' 点：'.(isset($pt['price']) ? PointEvents::describe($pt['price'], $pt['price']->action, (float) $pt['units'], $pt['description'] ?? null) : '预留'),
                        'idempotency_key' => 'hold:'.$id, 'exempt' => $ctx['exempt'],
                    ]);
                }
                $row = DB::table('reservations')->where('id', $id)->first();
                $row->_fresh = true;

                return $row;
            }, 3); // 死锁自动重试
        } catch (QueryException $e) {
            $row = DB::table('reservations')->where('company_id', $companyId)->where('idempotency_key', $idem)->first();
            if ($row === null) {
                throw $e;
            }

            return $this->replayReservation($row, $m->key, $qty);
        }
        if (empty($row->_fresh)) {
            // 事务里发现并发的同键请求先建好了
            return $this->replayReservation($row, $m->key, $qty);
        }

        return $this->reservationResult($row, false);
    }

    /** @return array<string, mixed> */
    private function reservationResult(object $r, bool $duplicate): array
    {
        return [
            'reservation_id' => (int) $r->id,
            'granted' => (int) $r->qty,
            'status' => $r->status,
            'expires_at' => \Illuminate\Support\Carbon::parse($r->expires_at)->toIso8601String(),
            'duplicate' => $duplicate,
        ];
    }

    /** 释放预留（任务取消 / 过期）。调用方在事务里。返回是否真的释放了。 */
    private function releaseLocked(object $res, string $status): bool
    {
        $monthly = $this->lockMonthly((int) $res->company_id, (string) $res->meter_key, (string) $res->month);
        $res = DB::table('reservations')->where('id', $res->id)->lockForUpdate()->first();
        if ($res->status !== 'ACTIVE') {
            return false;
        }
        DB::table('usage_monthly')->where('id', $monthly->id)->update(['reserved' => max(0, (int) $monthly->reserved - (int) $res->qty), 'updated_at' => now()]);
        DB::table('reservations')->where('id', $res->id)->update(['status' => $status, 'overage_hold_micros' => 0, 'updated_at' => now()]);
        $this->adjustHold((int) $res->company_id, -(int) $res->overage_hold_micros);
        if ($res->meter_key === PointsMode::METER && (int) $res->qty > 0) {
            $ctx = $this->entitlements->context((int) $res->company_id);
            $free = $res->month === EntitlementService::month() ? $this->room($ctx, DB::table('usage_monthly')->where('id', $monthly->id)->first(), PointsMode::METER)['free'] : null;
            PointEvents::record([
                'company_id' => (int) $res->company_id, 'kind' => 'RELEASE', 'action' => $res->pt_action ?? null, 'units' => $res->pt_units ?? 0,
                'held' => -(int) $res->qty, 'balance_after' => $free === PHP_INT_MAX ? null : $free, 'price_id' => $res->pt_price_id ?? null, 'service' => (string) $res->service,
                'request_id' => $res->pt_request_id ?? null, 'reservation_id' => (int) $res->id,
                'origin_company_id' => $res->origin_company_id ?? null, 'delegation_id' => $res->delegation_id ?? null,
                'description' => ($status === 'EXPIRED' ? '冻结超时，' : '没有做成，').'冻结的 '.(int) $res->qty.' 点已退回'.(! empty($res->pt_description) ? '：'.$res->pt_description : ''),
                'idempotency_key' => 'release:'.$res->id, 'exempt' => $ctx['exempt'],
            ]);
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function release(int $companyId, int $reservationId): array
    {
        // 改记到付款企业的预留：原企业（origin_company_id）也能释放
        $res = DB::table('reservations')->where('id', $reservationId)
            ->where(fn ($q) => $q->where('company_id', $companyId)->orWhere('origin_company_id', $companyId))->first();
        if ($res === null) {
            throw BillingException::notFound('预留不存在');
        }
        $released = DB::transaction(fn () => $this->releaseLocked($res, 'RELEASED'));
        $res = DB::table('reservations')->where('id', $reservationId)->first();

        return ['reservation_id' => $reservationId, 'released' => $released, 'status' => $res->status];
    }

    /** billing:settle：释放过期预留 */
    public function releaseExpired(int $limit = 500): int
    {
        $n = 0;
        $rows = DB::table('reservations')->where('status', 'ACTIVE')->where('expires_at', '<', now())->orderBy('id')->limit($limit)->get();
        foreach ($rows as $res) {
            if (DB::transaction(fn () => $this->releaseLocked($res, 'EXPIRED'))) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * 记用量（§5.2 POST /commit）。
     *
     * @param  array<string, mixed>  $in  meter, qty, reservation_id?, keep_reservation?, allow_over?, idempotency_key, user_id?, ref_type?, ref_id?, detail?
     * @return array<string, mixed>
     */
    public function commit(int $companyId, array $in, string $service): array
    {
        $meterIn = (string) $in['meter'];
        if (($action = PointsMode::translate($meterIn)) !== null && PointsMode::freeRef($meterIn, $in['ref_type'] ?? null)) {
            // 价目表写明不收的（验证码短信，复测 M1）：照老计量项记条数（成本账），不折点
            return $this->commitCore($companyId, $in, $service);
        }
        if ($action !== null) {
            // 折成点数的老计量项：按价目表折点，扣 points（qty 是老单位：次 / 分钟 / 张 / 条）
            $in['pt'] = ['action' => $action, 'units' => (string) $in['qty'], 'legacy_meter' => $meterIn] + (array) ($in['pt'] ?? []);
            $in['meter'] = PointsMode::METER;
        } elseif (PointsMode::costOnly($meterIn) && ($action = PointsMode::aiPointsAction($in)) !== null) {
            // 官网 AI、隐患识别：ai_points 那一笔照记（成本账），另按价目表扣一笔点数（同一个幂等键加后缀，重试只扣一次）
            $r = $this->commitCore($companyId, $in, $service);
            $this->commitCore($companyId, [
                'meter' => PointsMode::METER, 'qty' => '0', 'idempotency_key' => mb_substr((string) $in['idempotency_key'], 0, 120).':pt',
                'user_id' => $in['user_id'] ?? 0, 'ref_type' => $in['ref_type'] ?? null, 'ref_id' => $in['ref_id'] ?? null,
                'origin_company_id' => $in['origin_company_id'] ?? null, 'delegation_id' => $in['delegation_id'] ?? null,
                'pt' => ['action' => $action, 'units' => '1'],
            ], $service);

            return $r;
        }

        return $this->commitCore($companyId, $in, $service);
    }

    /** @return array<string, mixed> */
    private function commitCore(int $companyId, array $in, string $service): array
    {
        $m = $this->flowMeter((string) $in['meter']);
        $units = self::units($in['qty']);
        $ptPrice = null;
        if ($m->key === PointsMode::METER && isset($in['pt']['action'])) {
            // 带预留：用冻结那一刻锁定的价；不带：用现在的价
            $resRow = empty($in['reservation_id']) ? null : DB::table('reservations')->where('id', (int) $in['reservation_id'])->where('company_id', $companyId)
                ->where('meter_key', PointsMode::METER)->first(['pt_price_id', 'qty']);
            $locked = $resRow?->pt_price_id;
            $ptPrice = $locked ? DB::table('point_prices')->where('id', (int) $locked)->first() : null;
            $ptPrice ??= app(PointPrices::class)->currentOrFail((string) $in['pt']['action']);
            $units = self::pointUnits($ptPrice, (string) $in['pt']['units'], (int) ($in['pt']['chars'] ?? 0)) + max(0, (int) ($in['pt']['add_points'] ?? 0)) * self::UNIT;
            // 复测 M2：带冻结结算时不得超过冻结量——多出的（改大单位数、超长加点）按冻结量封顶，不记成白送的 overflow
            if ($resRow !== null && (int) $resRow->qty > 0) {
                $units = min($units, (int) $resRow->qty * self::UNIT);
            }
        }
        $idem = (string) $in['idempotency_key'];
        $ctx = $this->entitlements->context($companyId);
        $month = EntitlementService::month();

        $done = DB::table('usage_ledger')->where('company_id', $companyId)->where('idempotency_key', $idem)->first();
        if ($done !== null) {
            return $this->commitResult($done, true);
        }

        try {
            $ledger = DB::transaction(function () use ($ctx, $m, $companyId, $units, $idem, $in, $service, $month, $ptPrice) {
                $monthly = $this->lockMonthly($companyId, $m->key, $month);
                $again = DB::table('usage_ledger')->where('company_id', $companyId)->where('idempotency_key', $idem)->first();
                if ($again !== null) {
                    return $again;
                }
                // 小数用量：和本月零头合起来，整数部分入账，余数留到下次（跨月零头清零，最多少记不到 1）
                $sum = (int) $monthly->frac_units + $units;
                $qty = intdiv($sum, self::UNIT);
                $frac = $sum % self::UNIT;

                // 带预留：先把预留的量还回去（用量已经发生了，后面不再拒绝）
                $reservationId = null;
                $fromReservation = false;
                $res = empty($in['reservation_id']) ? null
                    : DB::table('reservations')->where('id', (int) $in['reservation_id'])->where('company_id', $companyId)->first();
                // 预留找不到 / 计量项对不上：不报错，按「不带预留」照记（用量已经发生了）；过期 / 已释放的预留同样照记
                if ($res !== null && $res->meter_key === $m->key) {
                    $reservationId = (int) $res->id;
                    $fromReservation = true;
                    $resMonthly = $res->month === $month ? $monthly : $this->lockMonthly($companyId, $m->key, (string) $res->month);
                    $res = DB::table('reservations')->where('id', $res->id)->lockForUpdate()->first();
                    if ($res->status === 'ACTIVE') {
                        $keep = ! empty($in['keep_reservation']);
                        $back = $keep ? min((int) $res->qty, $qty) : (int) $res->qty;
                        DB::table('usage_monthly')->where('id', $resMonthly->id)->update(['reserved' => max(0, (int) $resMonthly->reserved - $back), 'updated_at' => now()]);
                        $left = (int) $res->qty - $back;
                        $stillActive = $keep && $left > 0;
                        // 预占的余额按剩下的量同比例保留，其余退回（这次真用掉的续用下面按实际记应付）
                        $hold = (int) $res->overage_hold_micros;
                        $newHold = $stillActive && (int) $res->qty > 0 ? intdiv($hold * $left, (int) $res->qty) : 0;
                        DB::table('reservations')->where('id', $res->id)->update([
                            'qty' => $keep ? $left : $res->qty,
                            'status' => $stillActive ? 'ACTIVE' : 'COMMITTED',
                            'overage_hold_micros' => $newHold,
                            'updated_at' => now(),
                        ]);
                        $this->adjustHold($companyId, $newHold - $hold);
                        if ($res->month === $month) {
                            $monthly = DB::table('usage_monthly')->where('id', $monthly->id)->first();
                        }
                    }
                }

                $room = $this->room($ctx, $monthly, $m->key);
                // commit 是「事后记账」：默认永不拒绝（超出的记 overflow）；调用方要「先扣后做」可传 strict=true，额度不够时 402 且不记
                $mayExceed = empty($in['strict']) || $fromReservation || ! empty($in['allow_over']) || ! $this->entitlements->enforced($ctx, $m);
                if (! $mayExceed && $qty > $room['free']) {
                    $this->admitShortfall($ctx, $m, $qty - max(0, $room['free']), $room['limit'], (int) $monthly->plan_used, (int) $monthly->plan_used + (int) $monthly->reserved + $qty);
                }

                // 扣减顺序：套餐 → 资源包（先到期先用）→ 续用 → （不能续用但用量已经发生）记在套餐上
                $left = $qty;
                $fromPlan = min($left, $room['plan_remaining']);
                $left -= $fromPlan;
                $fromPack = 0;
                $allocations = [];
                if ($left > 0 && ! $ctx['exempt']) {
                    $packs = $this->entitlements->activePacksQuery($companyId, $m->key)->whereColumn('used', '<', 'total')
                        ->orderByRaw('CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END')->orderBy('expires_at')->orderBy('id')
                        ->lockForUpdate()->get();
                    foreach ($packs as $p) {
                        if ($left <= 0) {
                            break;
                        }
                        $take = min($left, (int) $p->total - (int) $p->used);
                        if ($take <= 0) {
                            continue;
                        }
                        DB::table('pack_instances')->where('id', $p->id)->update(['used' => (int) $p->used + $take, 'updated_at' => now()]);
                        $allocations[] = ['pack_instance_id' => (int) $p->id, 'qty' => $take];
                        $fromPack += $take;
                        $left -= $take;
                    }
                }
                $over = 0;
                $micros = 0;
                if ($left > 0 && $this->entitlements->canOverage($ctx, $m)) {
                    $over = $left;
                    $micros = $over * (int) $m->unit_price_micros;
                    $left = 0;
                    $wallet = $this->wallets->lock($companyId);
                    DB::table('wallets')->where('id', $wallet->id)->update([
                        'overage_pending_micros' => (int) $wallet->overage_pending_micros + $micros,
                        'updated_at' => now(),
                    ]);
                }
                $overflow = $left;

                DB::table('usage_monthly')->where('id', $monthly->id)->update([
                    'used' => (int) $monthly->used + $qty,
                    'plan_used' => (int) $monthly->plan_used + $fromPlan + $overflow,
                    'pack_used' => (int) $monthly->pack_used + $fromPack,
                    'overage_qty' => (int) $monthly->overage_qty + $over,
                    'overage_micros' => (int) $monthly->overage_micros + $micros,
                    'frac_units' => $frac,
                    'updated_at' => now(),
                ]);
                $id = DB::table('usage_ledger')->insertGetId([
                    'company_id' => $companyId,
                    'meter_key' => $m->key,
                    'month' => $month,
                    'qty' => $qty,
                    'qty_input' => self::unitsToString($units),
                    'plan_qty' => $fromPlan,
                    'pack_qty' => $fromPack,
                    'overage_qty' => $over,
                    'overflow_qty' => $overflow,
                    'overage_micros' => $micros,
                    'reservation_id' => $reservationId,
                    'idempotency_key' => $idem,
                    'user_id' => (int) ($in['user_id'] ?? 0),
                    'service' => mb_substr($service, 0, 48),
                    'ref_type' => isset($in['ref_type']) ? mb_substr((string) $in['ref_type'], 0, 48) : null,
                    'ref_id' => isset($in['ref_id']) ? mb_substr((string) $in['ref_id'], 0, 128) : null,
                    'detail' => isset($in['detail']) ? json_encode($in['detail'], JSON_UNESCAPED_UNICODE) : null,
                    'pack_allocations' => $allocations === [] ? null : json_encode($allocations),
                    'exempt' => $ctx['exempt'],
                    'origin_company_id' => $in['origin_company_id'] ?? null,
                    'delegation_id' => isset($in['delegation_id']) ? mb_substr((string) $in['delegation_id'], 0, 64) : null,
                    'created_at' => now(),
                ]);

                if ($m->key === PointsMode::METER) {
                    $after = $this->room($ctx, DB::table('usage_monthly')->where('id', $monthly->id)->first(), $m->key);
                    $free = $after['free'] === PHP_INT_MAX ? null : $after['free'];
                    $held = $reservationId !== null ? (int) DB::table('reservations')->where('id', $reservationId)->value('qty') : 0;
                    $resRow = $reservationId !== null ? DB::table('reservations')->where('id', $reservationId)->first() : null;
                    PointEvents::record([
                        'company_id' => $companyId, 'user_id' => (int) ($in['user_id'] ?? 0), 'kind' => 'CHARGE',
                        'action' => $ptPrice->action ?? ($resRow->pt_action ?? null), 'units' => isset($in['pt']['units']) ? self::unitsToString(self::units((string) $in['pt']['units'])) : 0,
                        'points' => '-'.self::unitsToString($units), 'held' => $fromReservation && $resRow !== null && $resRow->status !== 'ACTIVE' ? -$held : 0,
                        'balance_after' => $free, 'price_id' => $ptPrice->id ?? ($resRow->pt_price_id ?? null), 'service' => $service,
                        'request_id' => $in['pt']['request_id'] ?? ($resRow->pt_request_id ?? null), 'ref_type' => $in['ref_type'] ?? null, 'ref_id' => $in['ref_id'] ?? null,
                        'reservation_id' => $reservationId, 'ledger_id' => $id,
                        'origin_company_id' => $in['origin_company_id'] ?? null, 'delegation_id' => $in['delegation_id'] ?? null,
                        'description' => $ptPrice !== null
                            ? PointEvents::describe($ptPrice, $ptPrice->action, (float) $in['pt']['units'], $in['pt']['description'] ?? ($resRow->pt_description ?? null))
                            : (string) ($in['pt']['description'] ?? $resRow->pt_description ?? '扣点'),
                        'idempotency_key' => 'charge:'.$idem, 'exempt' => $ctx['exempt'],
                    ]);
                    if (! $ctx['exempt'] && $free !== null) {
                        PointEvents::lowBalanceAlert($companyId, $free, (int) $after['limit'], (int) $this->entitlements->activePacksQuery($companyId, $m->key)->sum('total'));
                    }
                } elseif (! $ctx['exempt'] && $room['limit'] > 0) {
                    $this->thresholdAlerts($ctx, $m, $room['limit'], (int) $monthly->plan_used + $fromPlan + $overflow, $month);
                }

                return DB::table('usage_ledger')->where('id', $id)->first();
            }, 3); // 死锁自动重试
        } catch (QueryException $e) {
            // 并发的同键请求先写成了（唯一索引），按幂等返回第一次的结果
            $ledger = DB::table('usage_ledger')->where('company_id', $companyId)->where('idempotency_key', $idem)->first();
            if ($ledger === null) {
                throw $e;
            }

            return $this->commitResult($ledger, true);
        }

        return $this->commitResult($ledger, false);
    }

    /** @return array<string, mixed> */
    private function commitResult(object $l, bool $duplicate): array
    {
        $micros = (int) $l->overage_micros;

        return [
            'ledger_id' => (int) $l->id,
            'qty' => (int) $l->qty,
            'qty_input' => self::unitsToString(self::units((string) $l->qty_input)),
            // plan / pack / overage 是数量；gift / cash 是分。按量续用的钱由 billing:settle 每分钟从钱包扣，所以这里恒为 0
            'charged_from' => [
                'plan' => (int) $l->plan_qty + (int) $l->overflow_qty,
                'pack' => (int) $l->pack_qty,
                'overage' => (int) $l->overage_qty,
                'gift' => 0,
                'cash' => 0,
            ],
            'overage_cents' => intdiv($micros, Accounts::MICROS_PER_CENT),
            'overage_micros' => $micros,
            'overflow' => (int) $l->overflow_qty,
            'duplicate' => $duplicate,
        ];
    }

    private function thresholdAlerts(array $ctx, object $m, int $limit, int $planUsed, string $month): void
    {
        $pct = intdiv($planUsed * 100, $limit);
        foreach ($this->companies->thresholds($ctx['settings']) as $t) {
            if ($t > 0 && $pct >= $t) {
                $this->alerts->raise(
                    $ctx['company_id'],
                    $t >= 100 ? 'WARN' : 'INFO',
                    'QUOTA_THRESHOLD',
                    $m->name.'本月已用 '.$t.'%',
                    $m->name.'本月套餐额度 '.$limit.$m->unit.'，已用 '.$planUsed.$m->unit.'。',
                    ['meter' => $m->key, 'threshold' => $t, 'limit' => $limit, 'used' => $planUsed, 'month' => $month],
                    'quota:'.$ctx['company_id'].':'.$m->key.':'.$month.':'.$t,
                );
            }
        }
    }

    /** @return array<string, mixed> */
    public function acquire(int $companyId, string $meterKey, string $slotKey, int $ttl): array
    {
        $m = $this->catalog->meterOrFail($meterKey);
        if ($m->type !== 'RATE') {
            throw BillingException::invalid('METER_NOT_RATE', '只有并发类（RATE）计量项能占槽', ['meter' => $meterKey]);
        }
        $ctx = $this->entitlements->context($companyId);
        $limit = $this->entitlements->planLimit($ctx, $meterKey);

        return DB::transaction(function () use ($ctx, $m, $companyId, $meterKey, $slotKey, $ttl, $limit) {
            // 锁企业设置行，把「先数再占」串行化
            $this->companies->lock($companyId);
            $now = now();
            DB::table('concurrency_slots')->where('company_id', $companyId)->where('meter_key', $meterKey)->where('expires_at', '<=', $now)->delete();
            $mine = DB::table('concurrency_slots')->where('company_id', $companyId)->where('meter_key', $meterKey)->where('slot_key', $slotKey)->first();
            if ($mine !== null) {
                DB::table('concurrency_slots')->where('id', $mine->id)->update(['expires_at' => $now->copy()->addSeconds($ttl), 'updated_at' => $now]);

                return ['acquired' => true, 'renewed' => true, 'limit' => $limit];
            }
            $count = DB::table('concurrency_slots')->where('company_id', $companyId)->where('meter_key', $meterKey)->count();
            if ($limit !== -1 && $this->entitlements->enforced($ctx, $m) && $count >= $limit) {
                throw BillingException::concurrencyLimit($meterKey, $limit);
            }
            DB::table('concurrency_slots')->insert([
                'company_id' => $companyId, 'meter_key' => $meterKey, 'slot_key' => $slotKey,
                'expires_at' => $now->copy()->addSeconds($ttl), 'created_at' => $now, 'updated_at' => $now,
            ]);

            return ['acquired' => true, 'renewed' => false, 'limit' => $limit, 'used' => $count + 1];
        }, 3); // 死锁自动重试
    }

    /** @return array<string, mixed> */
    public function releaseSlot(int $companyId, string $meterKey, string $slotKey): array
    {
        $n = DB::table('concurrency_slots')->where('company_id', $companyId)->where('meter_key', $meterKey)->where('slot_key', $slotKey)->delete();

        return ['released' => $n > 0];
    }

    /**
     * 存量上报（§5.2 POST /stock-report）。复核 P1-4：
     *   - value 可以带小数（各服务报 MB 时是 round(bytes/1048576, 4)），向上取整成整数存；
     *   - 按 (企业, 计量项, X-Service-Name) 各存一行，权益里的 used = 各服务之和（不再后写覆盖先写）。
     *
     * @return array<string, mixed>
     */
    public function stockReport(int $companyId, string $meterKey, string $valueInput, string $service): array
    {
        $m = $this->catalog->meterOrFail($meterKey);
        if ($m->type !== 'STOCK') {
            throw BillingException::invalid('METER_NOT_STOCK', '只有存量类（STOCK）计量项能上报', ['meter' => $meterKey]);
        }
        $value = self::ceilQty($valueInput);
        $service = mb_substr($service, 0, 48);
        $now = now();
        DB::table('stock_report_values')->upsert([[
            'company_id' => $companyId, 'meter_key' => $m->key, 'service' => $service, 'value' => $value,
            'value_input' => mb_substr($valueInput, 0, 32), 'reported_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]], ['company_id', 'meter_key', 'service'], ['value', 'value_input', 'reported_at', 'updated_at']);

        return [
            'meter' => $m->key, 'service' => $service, 'value' => $value, 'value_input' => $valueInput,
            'total' => $this->entitlements->stockValue($companyId, $m->key),
        ];
    }
}
