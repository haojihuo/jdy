<?php

namespace App\Jdy2Billing;

use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：按计量项类型问 billing「能不能」、报「用了多少」。
 *
 * 返回值约定（stock / cap / feature / consume 都一样）：
 *   true   billing 放行（调用方不再走上游原有的套餐判断）；
 *   抛 BillingDenied  billing 拒绝，异常的 render() 把 billing 的状态码和 body 原样回给前端；
 *   null   billing 没配置或不可用，调用方回落上游原逻辑（上游没有逻辑的地方就是放行，即契约 D11 的「小额即时操作放行」）。
 *
 * 为了少发请求：先用缓存的权益快照在本地比一次，本地判定「够」就直接放行；
 * 只有本地判定「不够」时才调 /check，让 billing 给出权威结论和拒绝 body（含 upgrade_to、can_overage 等，前端弹窗要用）。
 */
final class BillingGate
{
    /** 「越小越好」的 CAP：值必须 ≥ 上限（契约 §3：定时最短间隔检查方向相反） */
    private const REVERSED_CAPS = ['df_min_schedule_minutes'];

    /**
     * 当前对这家企业生效的上限：-1 = 不限（含 exempt、总开关关）；null = billing 没配置 / 不可用 / 不认识这个计量项。
     */
    public static function effectiveLimit(int $companyId, string $meter): ?int
    {
        $ent = BillingClient::entitlements($companyId);
        if ($ent === null) {
            return null;
        }
        if (self::unrestricted($ent)) {
            return -1;
        }

        return self::meterLimit($ent, $meter);
    }

    /**
     * 存量（STOCK）：$current 是调用方数出来的当前占用（不含这次），$qty 是这次要新增的量。
     */
    public static function stock(int $companyId, string $meter, int $current, int $qty = 1, int $userId = 0): ?bool
    {
        $ent = BillingClient::entitlements($companyId);
        if ($ent === null) {
            return null;
        }
        if (self::unrestricted($ent)) {
            return true;
        }
        $limit = self::meterLimit($ent, $meter);
        if ($limit === null) {
            return null;
        }
        if ($limit < 0 || $current + $qty <= $limit) {
            return true;
        }

        return self::ask($companyId, $userId, ['meter' => $meter, 'qty' => $qty, 'current' => $current]);
    }

    /**
     * 单次上限（CAP）：$value 是这一次的大小（文件 MB、单系统表单数、调度间隔分钟……）。
     */
    public static function cap(int $companyId, string $meter, int|float $value, int $userId = 0): ?bool
    {
        $ent = BillingClient::entitlements($companyId);
        if ($ent === null) {
            return null;
        }
        if (self::unrestricted($ent)) {
            return true;
        }
        $limit = self::meterLimit($ent, $meter);
        if ($limit === null) {
            return null;
        }
        $reversed = in_array($meter, self::REVERSED_CAPS, true);
        if ($limit < 0 || ($reversed ? $value >= $limit : $value <= $limit)) {
            return true;
        }

        return self::ask($companyId, $userId, ['meter' => $meter, 'qty' => is_float($value) ? (int) ceil($value) : $value]);
    }

    /**
     * 功能开关（FEATURE）。网关已经按路由前缀拦了一层；这里给网关管不到的入口用（比如 crontab 直连）。
     */
    public static function feature(int $companyId, string $feature, int $userId = 0): ?bool
    {
        $ent = BillingClient::entitlements($companyId);
        if ($ent === null) {
            return null;
        }
        if (self::unrestricted($ent)) {
            return true;
        }
        $features = is_array($ent['features'] ?? null) ? $ent['features'] : [];
        if (! array_key_exists($feature, $features)) {
            return null;
        }
        if ((int) $features[$feature] === 1) {
            return true;
        }

        return self::ask($companyId, $userId, ['meter' => $feature, 'qty' => 1]);
    }

    /**
     * 月度用量（FLOW）只问不扣：本地快照判定够就放行；判定不够再问 /check（billing 会算上资源包、余额续用和钱包余额）。
     * 给「判断要在事务里做、记账要等事务提交后再做」的地方用（比如数据工厂建运行记录），配合 record() 事后记账。
     */
    public static function flow(int $companyId, string $meter, int $qty = 1, int $userId = 0): ?bool
    {
        if ($companyId <= 0 || $qty <= 0) {
            return true;
        }
        $ent = BillingClient::entitlements($companyId);
        if ($ent === null) {
            return null;
        }
        if (self::unrestricted($ent)) {
            return true;
        }
        $limit = self::meterLimit($ent, $meter);
        if ($limit === null) {
            return null;
        }
        $used = $ent['meters'][$meter]['used'] ?? null;
        if ($limit < 0 || (is_numeric($used) && (float) $used + $qty <= $limit)) {
            return true;
        }

        return self::ask($companyId, $userId, ['meter' => $meter, 'qty' => $qty]);
    }

    /**
     * 月度用量（FLOW）的小额即时操作：先记账（/commit，带幂等键，strict），billing 不让记就不做。
     * billing 不可用时放行，并把这笔写进待补账文件（PendingUsage），下次能连上时补交——契约 D11。
     *
     * @param  array<string, mixed>  $extra  ref_type / ref_id / detail
     */
    public static function consume(int $companyId, string $meter, int $qty, string $idempotencyKey, int $userId = 0, array $extra = []): ?bool
    {
        return self::commit($companyId, $meter, $qty, $idempotencyKey, $userId, $extra, true);
    }

    /**
     * 事后上报、不拦的用量（比如已经发出去的验证码短信）：走不带 strict 的 /commit——billing 默认只记不拦，
     * 超出额度的部分照样进用量账本（能续用的记应付）。从不抛异常；billing 拒绝也只记日志。
     *
     * @param  array<string, mixed>  $extra
     */
    public static function record(int $companyId, string $meter, int $qty, string $idempotencyKey, int $userId = 0, array $extra = []): void
    {
        try {
            self::commit($companyId, $meter, $qty, $idempotencyKey, $userId, $extra, false);
        } catch (\Throwable $e) {
            Log::warning('jdy2_billing.record_failed', ['company_id' => $companyId, 'meter' => $meter, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private static function commit(int $companyId, string $meter, int $qty, string $idempotencyKey, int $userId, array $extra, bool $strict): ?bool
    {
        if ($companyId <= 0 || $qty <= 0) {
            return true;
        }
        if (! BillingClient::configured()) {
            return null;
        }

        $payload = array_merge($extra, [
            'meter' => $meter,
            'qty' => $qty,
            'idempotency_key' => $idempotencyKey,
        ]);
        if ($userId > 0) {
            $payload['user_id'] = $userId;
        }

        // strict 只给「先记账再做事」的 consume：额度不足且不能续用时 billing 返回 402、不记账。
        // record 和待补账里存的都是不带 strict 的原 payload：事已经做了，只记账。
        $res = BillingClient::post('/commit', $companyId, $userId, $strict ? $payload + ['strict' => true] : $payload);
        if ($res === null) {
            PendingUsage::push($companyId, $userId, $payload);

            return null;
        }
        if ($res['status'] >= 200 && $res['status'] < 300) {
            PendingUsage::flushSometimes();

            return true;
        }
        if (BillingClient::isDenial($res['status'], $res['body'])) {
            if ($strict) {
                throw new BillingDenied($res['status'], $res['body']);
            }
            Log::info('jdy2_billing.record_over_quota', ['company_id' => $companyId, 'meter' => $meter, 'code' => $res['body']['code'] ?? null]);

            return null;
        }
        if (PendingUsage::retryable($res['status'])) {
            // 口令不对（没带 §5.1 码的 401/403）、路由还没上、限流：是配置或暂时性问题，不拦用户，留着补交
            Log::warning('jdy2_billing.commit_deferred', ['company_id' => $companyId, 'meter' => $meter, 'status' => $res['status']]);
            PendingUsage::push($companyId, $userId, $payload);

            return null;
        }

        // 400 / 422 这类参数错误：重试也不会成功，不进待补账；留 error 日志（带完整 payload）给对账
        Log::error('jdy2_billing.commit_rejected', ['company_id' => $companyId, 'meter' => $meter, 'status' => $res['status'], 'body' => $res['body'], 'payload' => $payload]);

        return null;
    }

    /**
     * @param  array<string, mixed>  $ent
     */
    private static function unrestricted(array $ent): bool
    {
        // exempt：平台企业、身份桥企业、INTERNAL（契约 D4、D5）；enforce=false：总开关关（只记不拦，D10）
        return ! empty($ent['exempt']) || (array_key_exists('enforce', $ent) && $ent['enforce'] === false);
    }

    /**
     * @param  array<string, mixed>  $ent
     */
    private static function meterLimit(array $ent, string $meter): ?int
    {
        $row = is_array($ent['meters'] ?? null) ? ($ent['meters'][$meter] ?? null) : null;
        if (! is_array($row) || ! array_key_exists('limit', $row) || ! is_numeric($row['limit'])) {
            return null;
        }
        // 单个计量项可以单独关拦截（契约 D10，平台计量项配置页）；快照里带了就照办，没带由 /check 决定
        if (array_key_exists('enforce', $row) && $row['enforce'] === false) {
            return -1;
        }

        return (int) $row['limit'];
    }

    /**
     * 本地判定超了，问 billing 要权威结论。
     *
     * @param  array<string, mixed>  $payload
     */
    private static function ask(int $companyId, int $userId, array $payload): ?bool
    {
        $res = BillingClient::post('/check', $companyId, $userId, $payload);
        if ($res === null) {
            return null;
        }
        if (BillingClient::isDenial($res['status'], $res['body'])) {
            throw new BillingDenied($res['status'], $res['body']);
        }
        if ($res['status'] >= 200 && $res['status'] < 300) {
            $data = BillingClient::unwrap($res['body']);
            if (is_array($data) && array_key_exists('allowed', $data)) {
                if ($data['allowed']) {
                    return true;
                }
                throw BillingDenied::fromCheck($data);
            }
        }
        Log::warning('jdy2_billing.check_unexpected', ['company_id' => $companyId, 'payload' => $payload, 'status' => $res['status']]);

        return null;
    }
}
