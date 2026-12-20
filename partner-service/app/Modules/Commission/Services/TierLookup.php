<?php

namespace App\Modules\Commission\Services;

use App\Modules\Core\Contracts\PartnerTier;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 伙伴在某一时刻的合作等级（契约 product/20 §3 跨包约定；N1 已交付，假实现已撤）。
 *
 * 调 N1 进程内接口 App\Modules\Core\Contracts\PartnerTier::tierAt()（TierEngine，以 pt_tier_history 时间线为准）。
 *   - 等级代码统一成 BASIC / GROWTH / CORE / STRATEGIC（套餐代码 PT_BASIC 等去掉 PT_ 前缀），与 billing 分成规则表的等级列对齐；
 *   - 总控口径：分成比例以 billing 分成规则表为准，这里带回的三个比例只是 N1 等级配置里的展示值（billing 规则缺行时才兜底）；
 *   - 接口抛异常 / 没给代码：返回 null，内部口回 503，billing 稍后重试（不按错误等级计提）；
 *   - code = NONE：付款时还不是合作伙伴，Attribution 记 not_partner_at_payment。
 */
class TierLookup
{
    public static function normalize(string $code): string
    {
        $c = strtoupper(trim($code));

        return str_starts_with($c, 'PT_') ? substr($c, 3) : $c;
    }

    /** @return array{code:string, first_rate_bp:int, renew_rate_bp:int, app_rate_bp:int, source:string}|null */
    public function at(int $subjectId, CarbonInterface $at): ?array
    {
        try {
            $r = app(PartnerTier::class)->tierAt($subjectId, $at); // 每次现取绑定（N1 TierEngine），不在构造时固定
        } catch (Throwable $e) {
            Log::warning('partner.commission.tier_failed', ['subject_id' => $subjectId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
        if (! is_array($r) || empty($r['code'])) {
            return null;
        }

        return [
            'code' => self::normalize((string) $r['code']),
            'first_rate_bp' => (int) ($r['first_rate_bp'] ?? 0),
            'renew_rate_bp' => (int) ($r['renew_rate_bp'] ?? 0),
            'app_rate_bp' => (int) ($r['app_rate_bp'] ?? 0),
            'source' => 'n1',
        ];
    }
}
