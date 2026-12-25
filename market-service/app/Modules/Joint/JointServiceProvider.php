<?php

namespace App\Modules\Joint;

use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Joint\Services\JointAgreements;
use Illuminate\Support\ServiceProvider;

final class JointServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 伙伴退出 / 清退 → 它参与的联合协议按「一方退出」处理（组合暂停 14 天）
        MarketEvents::on('partner.membership.*', static fn (string $type, array $p) => app(JointAgreements::class)->onMembership($type, $p));
        DualReview::executor('JOINT_TERMINATE', static function (array $p, object $req): array {
            $svc = app(JointAgreements::class);
            $ag = $svc->terminate($svc->byNo((string) $p['agreement_no']), '平台终止：'.$req->reason, (int) $req->reviewer_id);

            return ['agreement_no' => $ag->agreement_no, 'status' => $ag->status];
        });
    }
}
