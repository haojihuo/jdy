<?php

namespace App\Modules\License\Services;

use App\Modules\Core\Services\Notifier;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * license:sweep（每 5 分钟，契约 §7.2）：推进 C2 状态（K15、C3 节奏），按 CAS 写库，状态变化后作废网关快照、派 license_enforce。
 *   有到期日的授权（订阅、带期限的赠品 / 组合子授权）：ACTIVE →(到期) GRACE 7 天 → READONLY 30 天 → SUSPENDED 180 天 → EXPIRED（只改状态并通知，不删数据，C2）
 *   试用：ACTIVE →(到期) TRIAL_FROZEN 15 天（闸门按 READONLY 处理）→ EXPIRED（C3）
 *   K7：copy_convert_at 到了 → 转永久副本
 *   到期提醒 T-30 / T-7 / T-1 / T+0（站内信，超管）
 */
final class LicenseSweep
{
    public function __construct(private readonly Licenses $licenses, private readonly Notifier $notifier) {}

    public function run(int $limit = 500): array
    {
        $stats = ['grace' => 0, 'readonly' => 0, 'suspended' => 0, 'expired' => 0, 'frozen' => 0, 'converted' => 0, 'reminded' => 0, 'errors' => 0];
        $now = Clock::now();
        $ts = Clock::ts($now);
        $cfg = (array) config('market.license');
        $step = function (string $col, string $from, array $types, bool $trial, callable $fn) use ($ts, $limit, &$stats) {
            $q = DB::table('lic_licenses')->where('state', $from)->whereNotNull($col)->where($col, '<=', $ts)->limit($limit);
            $trial ? $q->where('type', 'TRIAL') : $q->where('type', '<>', 'TRIAL');
            foreach ($q->get() as $l) {
                try {
                    $fn($l);
                } catch (Throwable $e) {
                    $stats['errors']++;
                    report($e);
                }
            }
        };
        // 试用到期 → 冻结
        $step('expires_at', 'ACTIVE', [], true, function ($l) use ($now, $cfg, &$stats) {
            $this->licenses->setState($l, 'TRIAL_FROZEN', '试用到期', null, ['frozen_ends_at' => $now->addDays((int) $cfg['trial_frozen_days'])->format('Y-m-d H:i:s')]);
            $this->licenses->enforce($l, 'suspend', 'trial_frozen');
            $this->tell($l, '试用已到期，应用已只读', '付费转正可保留数据，'.$cfg['trial_frozen_days'].' 天内未转正将停用');
            $stats['frozen']++;
        });
        $step('frozen_ends_at', 'TRIAL_FROZEN', [], true, function ($l) use (&$stats) {
            $this->licenses->setState($l, 'EXPIRED', '试用冻结期满未转正');
            $this->tell($l, '试用已结束', '应用已停用；数据不会自动删除，可在「我的应用」卸载（卸载前可导出）');
            $stats['expired']++;
        });
        // 订阅 / 带期限授权
        $step('expires_at', 'ACTIVE', [], false, function ($l) use ($now, $cfg, &$stats) {
            $this->licenses->setState($l, 'GRACE', '到期进入宽限期', null, ['grace_ends_at' => $now->addDays((int) $cfg['grace_days'])->format('Y-m-d H:i:s')]);
            $this->tell($l, '应用已到期，进入 '.$cfg['grace_days'].' 天宽限期', '宽限期内正常使用，请尽快续费');
            $stats['grace']++;
        });
        $step('grace_ends_at', 'GRACE', [], false, function ($l) use ($now, $cfg, &$stats) {
            $this->licenses->setState($l, 'READONLY', '宽限期结束', null, ['readonly_ends_at' => $now->addDays((int) $cfg['readonly_days'])->format('Y-m-d H:i:s')]);
            $this->licenses->enforce($l, 'suspend', 'readonly');
            $this->tell($l, '应用已只读', '只能查看和导出，在办审批可以办完；'.$cfg['readonly_days'].' 天后停用。续费即恢复');
            $stats['readonly']++;
        });
        $step('readonly_ends_at', 'READONLY', [], false, function ($l) use ($now, $cfg, &$stats) {
            $this->licenses->setState($l, 'SUSPENDED', '只读期结束', null, ['retention_ends_at' => $now->addDays((int) $cfg['retention_days'])->format('Y-m-d H:i:s')]);
            $this->licenses->enforce($l, 'suspend', 'suspended');
            $this->tell($l, '应用已停用', '管理员仍可导出数据，数据保留 '.$cfg['retention_days'].' 天；续费即恢复');
            $stats['suspended']++;
        });
        $step('retention_ends_at', 'SUSPENDED', [], false, function ($l) use (&$stats) {
            $this->licenses->setState($l, 'EXPIRED', '数据保留期满');
            $this->tell($l, '应用数据保留期已满', '平台不会自动删除数据，如需删除请在「我的应用」卸载');
            $stats['expired']++;
        });
        // K7：转永久副本
        foreach (DB::table('lic_licenses')->whereNotNull('copy_convert_at')->where('copy_convert_at', '<=', $ts)->whereNull('converted_at')->where('mode', 'MANAGED')
            ->whereNotIn('state', ['REFUNDED', 'REVOKED'])->limit($limit)->get() as $l) {
            try {
                $this->licenses->convertToCopy((int) $l->id, '服务商退出，免费转为永久副本（K7）');
                $this->tell($l, '应用已转为永久副本', '服务商已退出，应用已免费转为您企业的永久副本，之后不再自动升级');
                $stats['converted']++;
            } catch (Throwable $e) {
                $stats['errors']++;
                report($e);
            }
        }
        // 到期提醒
        foreach ((array) $cfg['renew_remind_days'] as $d) {
            $day = $now->addDays((int) $d)->format('Y-m-d');
            foreach (DB::table('lic_licenses')->whereIn('type', ['SUBSCRIPTION', 'TRIAL'])->whereIn('state', ['ACTIVE'])->whereNotNull('expires_at')
                ->where('expires_at', '>=', $day.' 00:00:00')->where('expires_at', '<=', $day.' 23:59:59')->limit($limit)->get() as $l) {
                $this->notifier->notify('market.license.expiring', [['company_id' => (int) $l->company_id, 'role' => 'SUPER_ADMIN'], ['company_id' => (int) $l->company_id, 'role' => 'FINANCE']],
                    ['title' => $this->title($l).($d > 0 ? ' 还有 '.$d.' 天到期' : ' 今天到期'), 'content' => '到期后有 7 天宽限期，之后只读', 'link' => '/app-market/my-apps', 'ref' => 'exp:'.$l->id.':'.$d], ['inbox', 'sms']);
                $stats['reminded']++;
            }
        }

        return $stats;
    }

    private function tell(object $l, string $title, string $content): void
    {
        $this->notifier->notify('market.license.state', [['company_id' => (int) $l->company_id, 'role' => 'SUPER_ADMIN']],
            ['title' => $this->title($l).'：'.$title, 'content' => $content, 'link' => '/app-market/my-apps', 'ref' => 'lst:'.$l->id.':'.$title]);
    }

    private function title(object $l): string
    {
        return '「'.(DB::table('mkt_products')->where('id', $l->product_id)->value('title') ?? '应用').'」';
    }
}
