<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\TierEngine;
use Illuminate\Console\Command;

/**
 * 合作等级复核（product/20 §1.2，Core Schedule 自动排程，不需要另加 cron 行）：
 *   --mode=daily    每天 04:10：晋级立即生效；已通知且宽限期满的降级再算一次，仍不达标才降
 *   --mode=monthly  每月 1 日 04:40：全量复核，低于当前等级门槛的发降级通知（宽限 PARTNER_TIER_DOWNGRADE_GRACE_DAYS 天）
 * 可重复执行（同一天重复跑不会重复通知、不会重复降级）。--subject=<主体 id> 只跑一个。
 */
final class TierReviewCommand extends Command
{
    protected $signature = 'partner:tier-review {--mode=daily : daily | monthly} {--subject= : 只复核这个主体}';

    protected $description = '合作等级复核（晋级 / 降级通知与生效）';

    public function handle(TierEngine $engine): int
    {
        $mode = (string) $this->option('mode');
        if (! in_array($mode, ['daily', 'monthly'], true)) {
            $this->error('--mode 只能是 daily 或 monthly');

            return self::INVALID;
        }
        $sid = $this->option('subject');
        $this->line(json_encode(['mode' => $mode] + $engine->run($mode, $sid !== null && $sid !== '' ? (int) $sid : null), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
