<?php

namespace App\Console\Commands;

use App\Billing\Points\PointsMode;
use App\Billing\Points\PointsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 给企业发点数（平台赠送 / 测试发放）：发一个 12 个月有效的点数包，明细里记一笔「赠送」流水（说明写原因）。
 * 同一个 --key 只发一次（重复跑不重复发）。
 *
 *   php artisan billing:points-grant 24 20000 --reason=测试发放 --key=test-24-20261217
 */
class BillingPointsGrant extends Command
{
    protected $signature = 'billing:points-grant {company : 企业号} {points : 点数} {--reason=平台赠送 : 明细里写的原因} {--key= : 幂等键（同一个键只发一次）} {--months=12 : 有效月数}';

    protected $description = '统一点数：给企业发点数（记「赠送」流水）';

    public function handle(PointsService $points): int
    {
        $cid = (int) $this->argument('company');
        $n = (int) $this->argument('points');
        $reason = mb_substr(trim((string) $this->option('reason')) ?: '平台赠送', 0, 60);
        $key = trim((string) $this->option('key')) ?: 'grant:'.$cid.':'.$n.':'.now()->format('YmdHis');
        if ($cid <= 0 || $n <= 0 || $n > 10_000_000) {
            $this->error('企业号、点数不对');

            return self::FAILURE;
        }
        $tag = '#'.$key;
        if (DB::table('pack_instances')->where('company_id', $cid)->where('meter_key', PointsMode::METER)->where('remark', 'like', '%'.$tag)->exists()) {
            $this->info("企业 {$cid} 已经按 {$key} 发过，跳过");

            return self::SUCCESS;
        }
        $now = now();
        $id = DB::table('pack_instances')->insertGetId([
            'company_id' => $cid, 'pack_code' => null, 'meter_key' => PointsMode::METER, 'total' => $n, 'used' => 0,
            'source' => 'GRANT', 'order_no' => null, 'starts_at' => $now, 'expires_at' => $now->copy()->addMonths(max(1, (int) $this->option('months'))),
            'remark' => mb_substr($reason.' '.$tag, 0, 255), 'created_by' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
        // 明细里的说明：「测试发放 +20000 点」（syncPurchases 按包补流水，这里先写好，键相同不会重复）
        DB::table('point_events')->insertOrIgnore([
            'company_id' => $cid, 'user_id' => 0, 'kind' => 'GRANT', 'points' => $n, 'service' => 'billing',
            'idempotency_key' => 'pack:'.$id, 'description' => $reason.' +'.$n.' 点', 'created_at' => $now,
        ]);
        $points->syncPurchases($cid);
        $this->info("企业 {$cid} 发了 {$n} 点（{$reason}），点数包 #{$id}");

        return self::SUCCESS;
    }
}
