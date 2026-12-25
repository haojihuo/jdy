<?php

namespace App\Billing\Release;

use App\Billing\CompanyRegistry;
use App\Billing\Release\Export\Exports;
use App\Billing\SubscriptionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Jdy2\Release\Companies;
use Throwable;

/**
 * 释放前的挡住检查（契约 67 §6），唯一一份实现。冻结前、出批次时、清除每一家之前各跑一次，不用缓存。
 *
 * 原则：查不到、超时、格式不对、出现不认识的状态 = 挡住（unknown=true），绝不当成「没有」。
 */
class ReleaseHolds
{
    /** 每张表的 [算没办完的, 算办完的]；两边都不在 = 不认识 = 挡住 */
    private const STATES = [
        'orders' => [['PENDING'], ['PAID', 'CANCELLED', 'CLOSED']],
        'payments' => [['PENDING'], ['PAID', 'CLOSED', 'FAILED']],
        'recharges' => [['PENDING', 'SUBMITTED'], ['PAID', 'REJECTED', 'CLOSED']],
        'refunds' => [['PENDING', 'PROCESSING'], ['APPROVED', 'REJECTED']],
        'market_refunds' => [['PENDING'], ['REFUNDED', 'REJECTED']],
        'invoice_applications' => [['SUBMITTED', 'APPROVED'], ['ISSUED', 'REJECTED', 'WITHDRAWN', 'RED']],
        'wallet_adjustments' => [['PENDING'], ['APPROVED', 'REJECTED']],
    ];

    /** 各服务必须答全的项：[code => [文字, 挡什么]] */
    private const REMOTE = [
        'market' => ['REFUND_OPEN' => ['市场有没办完的退款', 'BOTH'], 'AFTERSALE_OPEN' => ['市场有没办完的售后或安装', 'BOTH']],
        'partner' => ['PARTNER' => ['有没结清的伙伴身份或清退', 'BOTH']],
        'workflow' => ['APPROVAL_RUNNING' => ['有在办审批', 'FREEZE']],
        'installer' => ['INSTALLING' => ['有正在安装或清理的系统', 'BOTH']],
    ];

    /** 平台双人可以放行的项；其他原因必须真的解决 */
    public const FORCEABLE = ['APPROVAL_RUNNING', 'ORDER_PENDING'];

    public function __construct(
        private readonly CompanyRegistry $companies,
        private readonly SubscriptionService $subscriptions,
    ) {}

    /**
     * @param  bool  $remote  false = 只查计费自己的（离截止还早时，不去打扰别的服务）
     * @return list<array{code: string, label: string, count: int|null, blocks: string, unknown: bool}>
     */
    public function check(object $case, bool $remote = true): array
    {
        $cid = (int) $case->company_id;
        $out = $this->local($case);
        if ($remote) {
            foreach (self::REMOTE as $service => $items) {
                array_push($out, ...$this->remote($service, $items, $cid));
            }
        }

        return $this->withoutForced($case, $out);
    }

    /**
     * 只查计费自己库里的（也给「锁内复查」用：同一个事务里不能去等别的服务）。
     *
     * @return list<array{code: string, label: string, count: int|null, blocks: string, unknown: bool}>
     */
    public function local(object $case): array
    {
        $cid = (int) $case->company_id;
        $out = [];
        $add = static function (string $code, string $label, ?int $count, string $blocks) use (&$out): void {
            if ($count === null || $count > 0) {
                $out[] = ['code' => $code, 'label' => $count === null ? $label.'（没查到）' : $label, 'count' => $count, 'blocks' => $blocks, 'unknown' => $count === null];
            }
        };

        $refusal = $this->refusal($cid);
        if ($refusal !== null) {
            $out[] = ['code' => 'PROTECTED', 'label' => $refusal, 'count' => 1, 'blocks' => 'BOTH', 'unknown' => false];
        }
        $paid = $this->paidNow($cid);
        $add('PAID', '已经续费或换了付费版本', $paid === null ? null : (int) $paid, 'BOTH');
        $add('ORDER_PENDING', '有没付完或没开通的订单', $this->sum([$this->open('orders', $cid), $this->open('payments', $cid), $this->unfulfilled($cid)]), 'BOTH');
        $add('RECHARGE_REVIEW', '有转账待审核', $this->open('recharges', $cid), 'BOTH');
        $add('REFUND_OPEN', '有没办完的退款', $this->sum([$this->open('refunds', $cid), $this->open('market_refunds', $cid)]), 'BOTH');
        $add('WALLET_ADJUST', '有没审完的钱包调整', $this->open('wallet_adjustments', $cid), 'BOTH');
        $add('SETTLEMENT', '有没结清的伙伴结算', $this->settlements($cid), 'BOTH');
        $add('INVOICE_OPEN', '有没办完的开票申请', $this->open('invoice_applications', $cid), 'PURGE');
        $add('WALLET_BALANCE', '钱包里还有钱', $this->wallet($cid), 'PURGE');
        $add('EXPORT_RUNNING', '客户正在导出数据，或导出的还没过期', $this->guard('rel_exports', static fn (): int => Exports::open($cid)), 'PURGE');
        $add('NOTICE', '清除前 30 天内没有电话联系上，管理员也没打开过页面', $this->unreached($case), 'PURGE');

        return $out;
    }

    /** @param list<array<string, mixed>> $holds */
    public static function blocks(array $holds, string $stage): bool
    {
        foreach ($holds as $h) {
            if (in_array($h['blocks'] ?? 'BOTH', ['BOTH', $stage], true)) {
                return true;
            }
        }

        return false;
    }

    /** 这家按属性或名单就不该进释放流程的原因；null = 可以 */
    public function refusal(int $cid): ?string
    {
        return match (true) {
            Companies::isProtected(Switches::site(), $cid) => '在不可清理名单里',
            $this->companies->isPlatform($cid) => '平台自己的企业',
            $this->companies->isBridge($cid) => '身份桥企业',
            in_array($this->subscriptions->find($cid)?->edition_code, ['INTERNAL', 'SANDBOX'], true) => '内部或沙箱企业',
            default => null,
        };
    }

    /** 现在是不是付费版且没到期；null = 查不到订阅 */
    public function paidNow(int $cid): ?bool
    {
        $s = $this->subscriptions->find($cid);
        if ($s === null || $s->edition_code === '') {
            return null;
        }

        return $s->edition_code !== 'FREE' && ($s->expires_at === null || Day::at($s->expires_at)->gt(Day::now()));
    }

    private function open(string $table, int $cid): ?int
    {
        [$open, $closed] = self::STATES[$table];

        return $this->guard($table, static function () use ($table, $cid, $open, $closed): ?int {
            $n = 0;
            foreach (DB::table($table)->where('company_id', $cid)->groupBy('status')->selectRaw('status, count(*) as n')->get() as $r) {
                if (in_array($r->status, $open, true)) {
                    $n += (int) $r->n;
                } elseif (! in_array($r->status, $closed, true)) {
                    return null;
                }
            }

            return $n;
        });
    }

    /** 已付款但没开通完的订单 */
    private function unfulfilled(int $cid): ?int
    {
        return $this->guard('orders', static fn (): int => DB::table('orders')->where('company_id', $cid)->where('status', 'PAID')->whereNull('fulfilled_at')->count());
    }

    /** 这家作为伙伴的结算明细，和它的订单带出来的结算明细；没到终态的都算 */
    private function settlements(int $cid): ?int
    {
        return $this->guard('partner_settlement_items', static fn (): int => DB::table('partner_settlement_items')->whereNotIn('status', ['SETTLED', 'VOID'])
            ->where(static fn ($w) => $w->where('partner_company_id', $cid)
                ->orWhereIn('order_no', DB::table('orders')->where('company_id', $cid)->select('order_no')))->count());
    }

    private function wallet(int $cid): ?int
    {
        return $this->guard('wallets', static function () use ($cid): int {
            $w = DB::table('wallets')->where('company_id', $cid)->first();

            return $w !== null && ((int) $w->cash_cents !== 0 || (int) $w->frozen_cents !== 0) ? 1 : 0;
        });
    }

    /** 短信只知道「发出」，不知道「收到」，所以不算联系上 */
    private function unreached(object $case): ?int
    {
        // 离清除还早，先不算挡住（真到清除那天一定会查）
        if ($case->status === 'KEPT' && Day::until((string) $case->keep_until) > 30) {
            return 0;
        }

        return $this->guard('rel_notices', static fn (): int => DB::table('rel_notices')->where('case_id', $case->id)->where('status', 'REACHED')
            ->whereIn('channel', ['PHONE', 'PAGE'])->where('sent_at', '>=', now()->subDays(30))->exists() ? 0 : 1);
    }

    /**
     * @param  array<string, array{string, string}>  $items
     * @return list<array{code: string, label: string, count: int|null, blocks: string, unknown: bool}>
     */
    private function remote(string $service, array $items, int $cid): array
    {
        $counts = $this->ask($service, $cid);
        $out = [];
        foreach ($items as $code => [$label, $blocks]) {
            $n = $counts[$code] ?? null;
            $n = is_int($n) && $n >= 0 ? $n : null;
            if ($n !== 0) {
                $out[] = ['code' => $code, 'label' => $n === null ? $label.'（没查到）' : $label, 'count' => $n, 'blocks' => $blocks, 'unknown' => $n === null];
            }
        }

        return $out;
    }

    /** @return array<string, mixed>|null null = 没查到 */
    private function ask(string $service, int $cid): ?array
    {
        $url = (string) config('release.holds.urls.'.$service);
        $token = (string) config('release.holds.token');
        if ($url === '' || $token === '') {
            return null;
        }
        try {
            $r = Http::connectTimeout(1)->timeout((int) config('release.holds.timeout', 5))->withoutRedirecting()->acceptJson()
                ->withHeaders(['X-Release-Holds-Token' => $token, 'X-Service-Name' => 'billing-service'])->get(rtrim($url, '/').'/'.$cid);
            $d = $r->status() === 200 ? $r->json('data') : null;
            if (! is_array($d) || ($d['company_id'] ?? null) !== $cid || ! is_array($d['counts'] ?? null)) {
                Log::warning('release.holds.bad_answer', ['service' => $service, 'company_id' => $cid, 'status' => $r->status()]);

                return null;
            }

            return $d['counts'];
        } catch (Throwable $e) {
            Log::warning('release.holds.failed', ['service' => $service, 'company_id' => $cid, 'error' => class_basename($e)]);

            return null;
        }
    }

    /** 平台双人放行过的（有期限）；没查到的不能放行 */
    private function withoutForced(object $case, array $holds): array
    {
        $forced = (array) (json_decode((string) ($case->purge_state ?? ''), true)['forced'] ?? []);

        return array_values(array_filter($holds, static fn (array $h): bool => $h['unknown']
            || ! in_array($h['code'], self::FORCEABLE, true)
            || ! isset($forced[$h['code']]) || (string) $forced[$h['code']] < Day::today()));
    }

    /** @param list<int|null> $ns */
    private function sum(array $ns): ?int
    {
        return in_array(null, $ns, true) ? null : array_sum($ns);
    }

    /** @param \Closure(): ?int $fn */
    private function guard(string $what, \Closure $fn): ?int
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Log::warning('release.holds.query_failed', ['what' => $what, 'error' => class_basename($e)]);

            return null;
        }
    }
}
