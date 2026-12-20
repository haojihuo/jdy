<?php

namespace App\Modules\Eligibility\Console;

use App\Modules\Eligibility\Services\ThresholdService;
use App\Modules\Eligibility\Sources\ActivityStats;
use Illuminate\Console\Command;

/** 每天 02:30：给近期打开过伙伴中心 / 有在途申请的企业预算 D 类指标（P2 §5.1） */
class EligibilityPrecompute extends Command
{
    protected $signature = 'partner:eligibility-precompute {--limit=5000}';

    protected $description = '伙伴门槛 D 类指标每日预计算';

    public function handle(ThresholdService $svc, ActivityStats $activity): int
    {
        $this->line(json_encode($svc->precomputeAll($activity, (int) $this->option('limit')), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
