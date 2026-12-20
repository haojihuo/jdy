<?php

namespace App\Support\Billing;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 调 billing-service 内部接口（契约 §5.2）的客户端。五个自研服务各放一份同样的代码（只有 config/billing.php 里的服务名不同），
 * 不做成共享包：各服务独立部署、独立 vendor，共享包反而要多一套发版流程。
 *
 * 约定：
 *  - 请求头：X-Billing-Internal-Token、X-Company-Id、X-User-Id（没有操作人传 0）、X-Service-Name（§2）。
 *  - 权益快照缓存 60 秒（§5.2）；exempt=true（平台企业、身份桥、INTERNAL 版）或 enforce=false 时所有检查本地直接放行，不打 billing。
 *  - billing 明确拒绝（402 / 403 / 409）→ 抛 BillingDenied，原样透传给前端（§5.1）。
 *  - billing 不可用（D11）：小操作放行，用量记进本服务的 billing_pending_commits，由 billing:flush-pending 每分钟补交；
 *    大任务（调用方传 $big = true）抛 503 BILLING_UNAVAILABLE。功能开关问不到时放行（fail-open，与网关一致）。
 *  - 幂等键自动加服务名前缀，同一个键重复提交（重试、补交）billing 只记一次。
 *  - BILLING_ENABLED=false、或没配 BILLING_URL / BILLING_INTERNAL_TOKEN 时整个接入关闭，行为回到接入之前。
 *  - 委托计费归属（委托第二批 W3 的透传方式，AI 生成增强 AIK 接到页面助手）：reserve / commit 可带
 *    $delegate = {delegate_id, payer_company_id}，带了就发 X-Delegate-Id 头、请求体放 payer_company_id；
 *    billing 只在带 X-Delegate-Id 时才采信 payer_company_id 并向 partner-service 核对委托单，这里不做判断。
 *    进待补账表的 commit 把归属一起存下（payload 的 _delegate 段），补交时照样带上。
 */
class BillingClient
{
    private const PREFIX = '/api/v1/internal/billing';

    /** billing 的拒绝码 → HTTP 状态（/check 用 200 + allowed:false 回答时，本地按这个补状态） */
    public const DENIAL_STATUS = [
        'QUOTA_EXCEEDED' => 402,
        'INSUFFICIENT_BALANCE' => 402,
        'FEATURE_NOT_IN_PLAN' => 403,
        'FINANCE_FORBIDDEN' => 403,
        'CONCURRENCY_LIMIT' => 409,
        'CHANNEL_NOT_ENABLED' => 400,
    ];

    public function enabled(): bool
    {
        return (bool) config('billing.enabled')
            && (string) config('billing.url') !== ''
            && (string) config('billing.token') !== '';
    }

    // ------------------------------------------------------------------
    // 权益快照
    // ------------------------------------------------------------------

    /**
     * 权益快照（§5.2 GET /entitlements/{companyId}），缓存 60 秒。
     * 关闭或问不到时回 null；问不到时短暂记一下「billing 挂了」，别让每个请求都去等超时。
     *
     * @return array<string, mixed>|null
     */
    public function entitlements(int $companyId, bool $fresh = false): ?array
    {
        if (! $this->enabled() || $companyId <= 0) {
            return null;
        }
        $key = self::cacheKey($companyId);
        if (! $fresh) {
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $cached;
            }
            if (Cache::get(self::downKey()) !== null) {
                return null;
            }
        }

        $r = $this->send('GET', '/entitlements/'.$companyId, [], $companyId, 0);
        if ($r->ok() && (is_array($r->data['meters'] ?? null) || is_array($r->data['features'] ?? null))) {
            Cache::put($key, $r->data, max(1, (int) config('billing.cache_ttl', 60)));

            return $r->data;
        }
        // 只有 billing 整体出问题才记全局的「挂了」；单家企业的 429 / 4xx 不能把所有企业都切到降级
        if ($r->isOutage()) {
            Cache::put(self::downKey(), 1, max(1, (int) config('billing.down_ttl', 10)));
        }

        return null;
    }

    public function forget(int $companyId): void
    {
        Cache::forget(self::cacheKey($companyId));
    }

    /** 这家企业不受限：平台企业、身份桥、INTERNAL 版（exempt），或者平台把总开关 enforce 关了 */
    public static function unrestricted(?array $snap): bool
    {
        return $snap !== null && (! empty($snap['exempt']) || (array_key_exists('enforce', $snap) && $snap['enforce'] === false));
    }

    /** @return array<string, mixed>|null 快照里某个计量项 */
    public static function meter(?array $snap, string $meter): ?array
    {
        $m = $snap['meters'][$meter] ?? null;

        return is_array($m) ? $m : null;
    }

    /** 某个计量项的上限：-1 = 不限；问不到 / 快照里没有 = null */
    public function limit(int $companyId, string $meter): ?float
    {
        $snap = $this->entitlements($companyId);
        if ($snap === null) {
            return null;
        }
        if (self::unrestricted($snap)) {
            return -1.0;
        }
        $limit = self::meter($snap, $meter)['limit'] ?? null;

        return is_numeric($limit) ? (float) $limit : null;
    }

    // ------------------------------------------------------------------
    // 只问不扣：功能开关 / STOCK / CAP
    // ------------------------------------------------------------------

    /**
     * 功能开关（f_*）。读快照判断；快照说关着时再问一次 /check 拿 billing 的标准回包（可能刚升级、缓存还旧）。
     * 问不到时放行（fail-open，D11）。
     *
     * @throws BillingDenied
     */
    public function feature(int $companyId, string $feature, int $userId = 0): void
    {
        $snap = $this->entitlements($companyId);
        if ($snap === null || self::unrestricted($snap)) {
            return;
        }
        $on = $snap['features'][$feature] ?? null;
        if ($on === null || (int) $on === 1) {
            return;
        }

        $r = $this->send('POST', '/check', ['meter' => $feature, 'qty' => 1], $companyId, $userId);
        if ($r->isDenied()) {
            throw $r->denial;
        }
        if ($r->isUnavailable()) {
            // 快照明确说没开，billing 这会儿又问不到：信快照
            throw BillingDenied::featureOff($feature);
        }
        // billing 说开着：快照旧了
        $this->forget($companyId);
    }

    /**
     * STOCK / CAP 检查（§5.2 POST /check）。$current 是调用方数出来的当前存量（billing 不数存量）；不给就用快照里的 used。
     * 快照就能判定「够」的（不限、或 当前 + 本次 ≤ 上限）不打 billing。
     *
     * @throws BillingDenied
     */
    public function check(int $companyId, string $meter, float $qty = 1, ?float $current = null, int $userId = 0, bool $big = false): void
    {
        if (! $this->enabled() || $companyId <= 0) {
            return;
        }
        $snap = $this->entitlements($companyId);
        if ($snap === null) {
            $this->whenDown($big, 'check', $companyId, $meter);

            return;
        }
        if (self::unrestricted($snap)) {
            return;
        }
        $m = self::meter($snap, $meter);
        if ($m !== null && is_numeric($m['limit'] ?? null)) {
            $limit = (float) $m['limit'];
            $type = strtoupper((string) ($m['type'] ?? 'STOCK'));
            $cur = $current ?? (float) ($m['used'] ?? 0);
            if ($limit < 0
                || ($type === 'CAP' && $qty <= $limit)
                || ($type !== 'CAP' && $type !== 'FLOW' && $cur + $qty <= $limit)) {
                return;
            }
        }

        $body = ['meter' => $meter, 'qty' => $qty];
        if ($current !== null) {
            $body['current'] = $current;
        } elseif ($m !== null && is_numeric($m['used'] ?? null)) {
            $body['current'] = (float) $m['used'];
        }
        $r = $this->send('POST', '/check', $body, $companyId, $userId);
        if ($r->isDenied()) {
            throw $r->denial;
        }
        if ($r->isUnavailable()) {
            $this->whenDown($big, 'check', $companyId, $meter);
        }
    }

    // ------------------------------------------------------------------
    // FLOW：预留 → 提交 / 释放
    // ------------------------------------------------------------------

    /**
     * 预留（§5.2 POST /reserve）。回 reservation_id；不用预留（关闭 / 不受限 / 不限量）或小操作碰上 billing 不可用时回 null。
     *
     * @throws BillingDenied 额度不够（402，原样）；大任务碰上 billing 不可用（503）
     */
    public function reserve(int $companyId, string $meter, float $qty, string $idempotencyKey, int $ttlSeconds = 1800, int $userId = 0, bool $big = true, ?array $delegate = null): ?string
    {
        if (! $this->enabled() || $companyId <= 0 || $qty <= 0) {
            return null;
        }
        $snap = $this->entitlements($companyId);
        if ($snap === null) {
            $this->whenDown($big, 'reserve', $companyId, $meter);

            return null;
        }
        if (self::unrestricted($snap)) {
            return null;
        }
        $limit = self::meter($snap, $meter)['limit'] ?? null;
        if (is_numeric($limit) && (float) $limit < 0) {
            return null;
        }

        $body = [
            'meter' => $meter,
            'qty' => $qty,
            'ttl_seconds' => max(30, $ttlSeconds),
            'idempotency_key' => $this->key($idempotencyKey),
        ];
        $delegate = self::delegate($delegate);
        $r = $this->send('POST', '/reserve', $body, $companyId, $userId, $delegate);
        if ($r->isKeyConflict()) {
            // 409（不是 CONCURRENCY_LIMIT）：这个键的预留已经提交或释放过了，billing 不再复用。
            // 说明是一次新的运行撞上了旧键：换一个新键重来一次；还冲突就按 billing 不可用处理（大任务 503，小操作放行），不崩。
            Log::warning('billing.reserve_key_conflict', ['company_id' => $companyId, 'meter' => $meter, 'key' => $body['idempotency_key']]);
            $body['idempotency_key'] = $this->key($idempotencyKey.':'.bin2hex(random_bytes(6)));
            $r = $this->send('POST', '/reserve', $body, $companyId, $userId, $delegate);
        }
        if ($r->isDenied()) {
            throw $r->denial;
        }
        if ($r->isUnavailable()) {
            $this->whenDown($big, 'reserve', $companyId, $meter);

            return null;
        }
        $id = $r->data['reservation_id'] ?? null;

        return $id === null || $id === '' ? null : (string) $id;
    }

    /**
     * 记用量（§5.2 POST /commit）。同一个幂等键只记一次。
     * billing 不可用时写进待补账表，回 unavailable；billing 拒绝（事后补记被拒）回 denied，由调用方决定怎么办（一般只记日志）。
     *
     * @param  array{ref_type?: string, ref_id?: int|string, detail?: array<string, mixed>, keep_reservation?: bool}  $extra
     */
    public function commit(int $companyId, string $meter, float $qty, string $idempotencyKey, array $extra = [], ?string $reservationId = null, int $userId = 0, ?array $delegate = null): BillingResult
    {
        if (! $this->enabled() || $companyId <= 0 || $qty <= 0) {
            return BillingResult::success([]);
        }
        $snap = Cache::get(self::cacheKey($companyId));
        if (is_array($snap) && ! empty($snap['exempt']) && ! config('billing.commit_exempt', true)) {
            return BillingResult::success([]);
        }

        $payload = array_filter([
            'meter' => $meter,
            'qty' => round($qty, 4),
            'reservation_id' => $reservationId,
            'idempotency_key' => $this->key($idempotencyKey),
            'user_id' => $userId > 0 ? $userId : null,
            'ref_type' => $extra['ref_type'] ?? null,
            'ref_id' => isset($extra['ref_id']) ? (string) $extra['ref_id'] : null,
            'detail' => $extra['detail'] ?? null,
            // 带预留分多次提交（比如批量生成逐份提交）：每次只从预留里扣掉这次的量，剩下的预留继续有效
            'keep_reservation' => $reservationId !== null && ! empty($extra['keep_reservation']) ? true : null,
        ], static fn ($v): bool => $v !== null);

        $delegate = self::delegate($delegate);
        $r = $this->send('POST', '/commit', $payload, $companyId, $userId, $delegate);
        if ($r->isUnavailable()) {
            $this->queue($companyId, $userId, $delegate === null ? $payload : $payload + ['_delegate' => $delegate], $r->error);
        } elseif ($r->isDenied()) {
            Log::warning('billing.commit_denied', ['company_id' => $companyId, 'meter' => $meter, 'qty' => $qty, 'code' => $r->denial?->errorCode()]);
        }

        return $r;
    }

    /** 释放预留（任务取消 / 没做成）。尽力而为：释放不掉的由 billing 按 ttl 回收。 */
    public function release(int $companyId, ?string $reservationId, int $userId = 0): void
    {
        if (! $this->enabled() || $companyId <= 0 || $reservationId === null || $reservationId === '') {
            return;
        }
        $this->send('POST', '/release', ['reservation_id' => $reservationId], $companyId, $userId);
    }

    /**
     * 一次带计量的小操作 / 大任务：先预留（不够就拒），干活，成功了按预留提交，失败了释放。
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  array{ref_type?: string, ref_id?: int|string, detail?: array<string, mixed>}  $extra
     * @return T
     *
     * @throws BillingDenied
     */
    public function metered(int $companyId, string $meter, float $qty, string $idempotencyKey, Closure $work, bool $big = false, int $userId = 0, array $extra = []): mixed
    {
        $reservation = $this->reserve($companyId, $meter, $qty, $idempotencyKey, (int) config('billing.reserve_ttl', 1800), $userId, $big);
        try {
            $out = $work();
        } catch (Throwable $e) {
            $this->release($companyId, $reservation, $userId);

            throw $e;
        }
        $this->commit($companyId, $meter, $qty, $idempotencyKey, $extra, $reservation, $userId);

        return $out;
    }

    // ------------------------------------------------------------------
    // RATE：并发槽位
    // ------------------------------------------------------------------

    /**
     * 占一个并发槽位（§5.2 POST /concurrency/acquire）。占到了回 true；不用占（关闭 / 不受限 / 不限）或小操作碰上不可用回 false。
     *
     * @throws BillingDenied 409 CONCURRENCY_LIMIT（原样）；大任务碰上 billing 不可用（503）
     */
    public function acquire(int $companyId, string $meter, string $slotKey, int $ttlSeconds, int $userId = 0, bool $big = false): bool
    {
        if (! $this->enabled() || $companyId <= 0) {
            return false;
        }
        $snap = $this->entitlements($companyId);
        if ($snap === null) {
            $this->whenDown($big, 'acquire', $companyId, $meter);

            return false;
        }
        if (self::unrestricted($snap)) {
            return false;
        }
        $limit = self::meter($snap, $meter)['limit'] ?? null;
        if (is_numeric($limit) && (float) $limit < 0) {
            return false;
        }

        $r = $this->send('POST', '/concurrency/acquire', [
            'meter' => $meter,
            'slot_key' => $this->key($slotKey),
            'ttl_seconds' => max(30, $ttlSeconds),
        ], $companyId, $userId);
        if ($r->isDenied()) {
            throw $r->denial;
        }
        if ($r->isUnavailable()) {
            $this->whenDown($big, 'acquire', $companyId, $meter);

            return false;
        }
        if (array_key_exists('acquired', $r->data) && ! $r->data['acquired']) {
            throw new BillingDenied(409, [
                'code' => 'CONCURRENCY_LIMIT',
                'message' => '同时进行的任务数已达套餐上限，请等其他任务结束后再试。',
                'data' => ['meter' => $meter, 'limit' => $limit],
            ]);
        }

        return true;
    }

    /** 还槽位。尽力而为：还不掉的由 billing 按 ttl 回收。 */
    public function releaseSlot(int $companyId, string $meter, string $slotKey, int $userId = 0): void
    {
        if (! $this->enabled() || $companyId <= 0) {
            return;
        }
        $this->send('POST', '/concurrency/release', ['meter' => $meter, 'slot_key' => $this->key($slotKey)], $companyId, $userId);
    }

    // ------------------------------------------------------------------
    // 存量上报 / 待补账
    // ------------------------------------------------------------------

    /** 每晚上报存量（§5.2 POST /stock-report）。$value 是本服务自己的存量（存储类为 MB，不要先四舍五入） */
    public function stockReport(int $companyId, string $meter, float $value): bool
    {
        if (! $this->enabled() || $companyId <= 0) {
            return false;
        }

        // 数值（billing 收小数）：向上取整到 2 位小数（先 round 掉浮点噪声，免得 1.00 变成 1.01）；
        // 只报本服务自己的量，billing 按 X-Service-Name 分服务存、按企业求和
        $value = $value <= 0 ? 0 : ceil(round($value * 100, 6)) / 100;

        return $this->send('POST', '/stock-report', ['meter' => $meter, 'value' => $value], $companyId, 0)->ok();
    }

    /**
     * 把 billing 不可用时攒下的用量补交上去（billing:flush-pending 每分钟跑）。
     * 交上了、或 billing 明确不收（拒绝码）就删；还是不通的按指数退避再等。用量是钱，攒着的不主动丢。
     *
     * @return array{sent: int, rejected: int, waiting: int}
     */
    public function flushPending(int $limit = 200): array
    {
        $out = ['sent' => 0, 'rejected' => 0, 'waiting' => 0];
        if (! $this->enabled()) {
            return $out;
        }
        $rows = DB::table('billing_pending_commits')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            $payload = json_decode((string) $row->payload, true);
            if (! is_array($payload)) {
                DB::table('billing_pending_commits')->where('id', $row->id)->delete();

                continue;
            }
            // 预留在 billing 那边早过期了：补交时不再带它
            unset($payload['reservation_id']);
            $delegate = self::delegate(is_array($payload['_delegate'] ?? null) ? $payload['_delegate'] : null);
            unset($payload['_delegate']);
            $r = $this->send('POST', '/commit', $payload, (int) $row->company_id, (int) $row->user_id, $delegate);
            if ($r->ok() || $r->isDenied()) {
                if ($r->isDenied()) {
                    $out['rejected']++;
                    Log::warning('billing.pending_rejected', ['company_id' => $row->company_id, 'key' => $row->idempotency_key, 'code' => $r->denial?->errorCode()]);
                } else {
                    $out['sent']++;
                }
                DB::table('billing_pending_commits')->where('id', $row->id)->delete();

                continue;
            }
            $attempts = (int) $row->attempts + 1;
            if ($attempts === (int) config('billing.pending_alert_attempts', 30)) {
                Log::error('billing.pending_stuck', ['company_id' => $row->company_id, 'key' => $row->idempotency_key, 'attempts' => $attempts]);
            }
            DB::table('billing_pending_commits')->where('id', $row->id)->update([
                'attempts' => $attempts,
                'last_error' => mb_substr($r->error, 0, 250),
                'next_attempt_at' => now()->addSeconds(min(3600, 30 * (2 ** min(7, $attempts)))),
                'updated_at' => now(),
            ]);
            $out['waiting']++;
        }

        return $out;
    }

    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $payload */
    private function queue(int $companyId, int $userId, array $payload, string $error): void
    {
        try {
            DB::table('billing_pending_commits')->insertOrIgnore([
                'idempotency_key' => (string) $payload['idempotency_key'],
                'company_id' => $companyId,
                'user_id' => max(0, $userId),
                'meter' => (string) $payload['meter'],
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'attempts' => 0,
                'last_error' => mb_substr($error, 0, 250),
                'next_attempt_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            // 连待补账都记不上：只能写日志，靠日志对账补
            Log::error('billing.pending_queue_failed', ['company_id' => $companyId, 'payload' => $payload, 'error' => $e->getMessage()]);
        }
    }

    /** billing 不可用：大任务拒（503），小操作放行并记日志 */
    private function whenDown(bool $big, string $op, int $companyId, string $meter): void
    {
        Log::warning('billing.unavailable', ['op' => $op, 'company_id' => $companyId, 'meter' => $meter, 'big' => $big]);
        if ($big) {
            throw BillingDenied::unavailable();
        }
    }

    private function key(string $key): string
    {
        $service = (string) config('billing.service');
        $prefix = $service.':';

        return str_starts_with($key, $prefix) ? $key : $prefix.$key;
    }

    /**
     * 规整委托归属：delegate_id 不是正整数就当没有。
     *
     * @param  array<string, mixed>|null  $ctx
     * @return array{delegate_id: int, payer_company_id: int}|null
     */
    public static function delegate(?array $ctx): ?array
    {
        if ($ctx === null) {
            return null;
        }
        $id = is_numeric($ctx['delegate_id'] ?? null) ? (int) $ctx['delegate_id'] : 0;
        if ($id <= 0) {
            return null;
        }
        $payer = is_numeric($ctx['payer_company_id'] ?? null) ? (int) $ctx['payer_company_id'] : 0;

        return ['delegate_id' => $id, 'payer_company_id' => max(0, $payer)];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array{delegate_id: int, payer_company_id: int}|null  $delegate  只有 /reserve、/commit 会传
     */
    private function send(string $method, string $path, array $body, int $companyId, int $userId, ?array $delegate = null): BillingResult
    {
        $url = rtrim((string) config('billing.url'), '/').self::PREFIX.$path;
        $headers = [
            'X-Billing-Internal-Token' => (string) config('billing.token'),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) max(0, $userId),
            'X-Service-Name' => (string) config('billing.service'),
        ];
        if ($delegate !== null) {
            $headers['X-Delegate-Id'] = (string) $delegate['delegate_id'];
            if ($delegate['payer_company_id'] > 0) {
                $body['payer_company_id'] = $delegate['payer_company_id'];
            }
        }
        try {
            $timeout = max(1, (int) config('billing.timeout', 3));
            $request = Http::timeout($timeout)->connectTimeout(min(2, $timeout))->acceptJson()->withHeaders($headers);
            $response = $method === 'GET' ? $request->get($url) : $request->post($url, $body);
        } catch (Throwable $e) {
            return BillingResult::unavailable(mb_substr($e->getMessage(), 0, 200));
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $code = isset($json['code']) ? (string) $json['code'] : null;

        if ($response->successful()) {
            $data = is_array($json['data'] ?? null) ? $json['data'] : ($code === null ? $json : []);
            if ($code !== null && $code !== 'OK' && isset(self::DENIAL_STATUS[$code])) {
                return BillingResult::denied(new BillingDenied(self::DENIAL_STATUS[$code], $json));
            }
            // /check 用 200 回答「不行」：{allowed:false, reason_code, ...}
            if (($data['allowed'] ?? null) === false) {
                $reason = (string) ($data['reason_code'] ?? 'QUOTA_EXCEEDED');
                $rest = array_diff_key($data, ['allowed' => true, 'reason_code' => true, 'message' => true]);

                return BillingResult::denied(new BillingDenied(self::DENIAL_STATUS[$reason] ?? 402, [
                    'code' => $reason,
                    'message' => (string) ($data['message'] ?? $json['message'] ?? '额度不足'),
                    'data' => $rest,
                ]));
            }

            return BillingResult::success($data);
        }

        if ($code !== null && isset(self::DENIAL_STATUS[$code]) && in_array($response->status(), [400, 402, 403, 409], true)) {
            return BillingResult::denied(new BillingDenied($response->status(), $json));
        }

        Log::warning('billing.bad_response', ['path' => $path, 'status' => $response->status(), 'code' => $code]);

        return BillingResult::unavailable('HTTP '.$response->status().($code !== null ? ' '.$code : ''), $response->status());
    }

    /** 字节 → MB（存储类计量的单位）；不足 0.0001 MB 的按 0.0001 算，免得小文件被四舍五入成 0 而绕过检查 */
    public static function mb(int $bytes): float
    {
        return $bytes <= 0 ? 0.0 : max(0.0001, round($bytes / 1048576, 4));
    }

    public static function cacheKey(int $companyId): string
    {
        return 'billing:ent:'.$companyId;
    }

    private static function downKey(): string
    {
        return 'billing:down';
    }
}
