<?php

namespace App\Billing\Release;

use App\Billing\Points\PointsEntitlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 权益快照加一个 data_hold（契约 67 §1）：null / frozen / releasing / released，各服务只判「非空」。
 * 开关全关且没有清除过的企业：返回和父类逐字节一样，不多这个键。
 */
class ReleaseEntitlementService extends PointsEntitlementService
{
    public function snapshot(int $companyId, bool $waitUsage = false): array
    {
        $p = parent::snapshot($companyId, $waitUsage);
        $paid = $p['exempt'] || ($p['edition'] !== 'FREE' && $p['status'] === 'ACTIVE');
        $hold = $this->hold($companyId, $paid);
        if ($hold !== null) {
            $p['data_hold'] = $hold;
            $p['version'] = substr(sha1($p['version'].'|hold|'.$hold), 0, 16);
        } elseif (Switches::enabled()) {
            $p['data_hold'] = null;
        }

        return $p;
    }

    /** 缓冲期内导出不限行数，方便客户把数据拿走 */
    public function planLimit(array $ctx, string $meterKey): int
    {
        if ($meterKey === 'form_export_max_rows' && Switches::enabled() && $this->state((int) $ctx['company_id']) === 'BUFFER') {
            return -1;
        }

        return parent::planLimit($ctx, $meterKey);
    }

    private function hold(int $companyId, bool $paid): ?string
    {
        return match ($this->state($companyId)) {
            // 清除一旦开始就回不去，和开关、付没付款都没关系
            'PURGING' => 'releasing',
            'PURGED' => 'released',
            // 续费立即恢复，不等巡检改状态
            'KEPT' => Switches::freeze() && ! $paid ? 'frozen' : null,
            default => null,
        };
    }

    private function state(int $companyId): ?string
    {
        try {
            $all = DB::table('rel_cases')->where('company_id', $companyId)->where('scope', 'COMPANY')
                ->whereIn('status', ['BUFFER', 'KEPT', 'PURGING', 'PURGED'])->pluck('status')->all();
        } catch (Throwable $e) {
            Log::warning('release.state_failed', ['company_id' => $companyId, 'error' => class_basename($e)]);

            return null;
        }
        foreach (['PURGED', 'PURGING', 'KEPT', 'BUFFER'] as $s) {
            if (in_array($s, $all, true)) {
                return $s;
            }
        }

        return null;
    }
}
