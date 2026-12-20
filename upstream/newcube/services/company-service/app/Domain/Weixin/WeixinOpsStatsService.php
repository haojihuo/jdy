<?php

namespace App\Domain\Weixin;

use App\Models\Tenant\WeixinFollower;
use App\Models\Tenant\WeixinInboundMessage;
use App\Models\Tenant\WeixinMemberBind;
use App\Models\Tenant\WeixinPush;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Lightweight ops snapshot for WeChat OA messaging health.
 */
class WeixinOpsStatsService
{
    /**
     * @return array<string, mixed>
     */
    public function snapshot(int $companyId): array
    {
        $cutoff = Carbon::now()->subHours(48);
        $dayAgo = Carbon::now()->subDay();

        $followerTotal = 0;
        $within48h = 0;
        $memberBound = 0;
        $inbound24h = 0;
        $pushFailed7d = 0;

        if ($this->hasTable('weixin_follower')) {
            $followerTotal = (int) WeixinFollower::query()
                ->where('openid', '!=', '')
                ->where(function ($q): void {
                    $q->whereNull('subscribe_status')
                        ->orWhere('subscribe_status', '!=', WeixinFollower::STATUS_UNSUBSCRIBED);
                })
                ->count();

            $within48h = (int) WeixinFollower::query()
                ->where('openid', '!=', '')
                ->where(function ($q): void {
                    $q->whereNull('subscribe_status')
                        ->orWhere('subscribe_status', '!=', WeixinFollower::STATUS_UNSUBSCRIBED);
                })
                ->where('last_interact_at', '>=', $cutoff)
                ->count();
        } elseif ($this->hasTable('weixin_inbound_message')) {
            // Legacy fallback when follower table empty/missing.
            $openids = WeixinInboundMessage::query()
                ->whereNotNull('openid')
                ->where('openid', '!=', '')
                ->distinct()
                ->pluck('openid');
            $followerTotal = $openids->count();
            $within48h = WeixinInboundMessage::query()
                ->where('received_at', '>=', $cutoff)
                ->whereNotNull('openid')
                ->where('openid', '!=', '')
                ->pluck('openid')
                ->unique()
                ->count();
        }

        if ($this->hasTable('weixin_member_bind')) {
            $memberBound = (int) WeixinMemberBind::query()->count();
        }

        if ($this->hasTable('weixin_inbound_message')) {
            $inbound24h = (int) WeixinInboundMessage::query()
                ->where('received_at', '>=', $dayAgo)
                ->count();
        }

        if ($this->hasTable('weixin_push')) {
            $pushFailed7d = (int) WeixinPush::query()
                ->where('updated_at', '>=', Carbon::now()->subDays(7))
                ->whereIn('status', [WeixinPush::STATUS_FAILED, WeixinPush::STATUS_PARTIAL])
                ->count();
        }

        return [
            'company_id' => $companyId,
            'follower_total' => $followerTotal,
            'within_48h_count' => $within48h,
            'member_bound_count' => $memberBound,
            'inbound_24h_count' => $inbound24h,
            'push_failed_7d_count' => $pushFailed7d,
            'generated_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ];
    }

    private function hasTable(string $table): bool
    {
        try {
            return Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }
}
