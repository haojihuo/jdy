<?php

namespace App\Billing;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 报表、数据流、单据规则的已用数：计费自己数不了，去问 installer-service（和安装前自检同一套数法）。
 *
 * 不拖慢页面：快照先给库里最近一次的数；超过 FRESH 秒就在「响应发出之后」再去问，下次就是新的。
 * 只有 ai-service（发布前要按它预告）会当场等一次，最多 1.5 秒。
 * 问不到：10 分钟内的旧数照用，再旧就是 null（页面写「未知」），不当 0。拦不拦由各服务自己现数，不看这里。
 */
final class LiveUsage
{
    public const KEYS = ['max_reports', 'data_factory_cards', 'max_docgen_rules'];

    private const SERVICE = 'installer-service';

    private const FRESH = 60;

    private const USABLE = 600;

    /** 权益快照开头调一次 */
    public function touch(int $companyId, bool $wait): void
    {
        try {
            if ($companyId <= 0 || (string) config('billing.live_usage_url') === '' || $this->age($companyId) < self::FRESH) {
                return;
            }
            if ($wait) {
                $this->refresh($companyId);
            } else {
                app()->terminating(fn () => $this->refresh($companyId));
            }
        } catch (Throwable $e) {
            $this->warn($companyId, $e);
        }
    }

    /** null = 未知 */
    public function used(int $companyId, string $key): ?int
    {
        $v = DB::table('stock_report_values')->where(['company_id' => $companyId, 'meter_key' => $key, 'service' => self::SERVICE])
            ->where('reported_at', '>=', now()->subSeconds(self::USABLE))->value('value');

        return $v === null ? null : (int) $v;
    }

    /** 三项里最旧的一项是多少秒前的；缺一项就算很旧 */
    private function age(int $companyId): int
    {
        $at = DB::table('stock_report_values')->where('company_id', $companyId)->where('service', self::SERVICE)
            ->whereIn('meter_key', self::KEYS)->pluck('reported_at');

        return $at->count() < count(self::KEYS) ? PHP_INT_MAX : max(0, now()->getTimestamp() - Carbon::parse($at->min())->getTimestamp());
    }

    private function refresh(int $companyId): void
    {
        try {
            // 同一家 15 秒内只问一次：既防并发，也防对方挂了还一直问
            if (! Cache::add('billing:live-usage:'.$companyId, 1, 15)) {
                return;
            }
            $r = Http::connectTimeout(0.5)->timeout(1.5)->acceptJson()->withHeaders([
                'X-Billing-Internal-Token' => (string) config('billing.internal_token'),
                'X-Company-Id' => (string) $companyId,
                'X-Service-Name' => 'billing-service',
            ])->get(rtrim((string) config('billing.live_usage_url'), '/').'/api/v1/internal/installer/live-usage');
            if (! $r->ok()) {
                throw new \RuntimeException('HTTP '.$r->status());
            }
            $now = now();
            $rows = [];
            foreach (self::KEYS as $k) {
                $v = $r->json('data.used.'.$k);
                if (is_int($v) && $v >= 0) {
                    $rows[] = [
                        'company_id' => $companyId, 'meter_key' => $k, 'service' => self::SERVICE, 'value' => $v,
                        'value_input' => (string) $v, 'reported_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
            if ($rows !== []) {
                DB::table('stock_report_values')->upsert($rows, ['company_id', 'meter_key', 'service'], ['value', 'value_input', 'reported_at', 'updated_at']);
            }
        } catch (Throwable $e) {
            $this->warn($companyId, $e);
        }
    }

    private function warn(int $companyId, Throwable $e): void
    {
        Log::warning('billing.live_usage_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 160)]);
    }
}
