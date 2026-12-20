<?php

namespace App\Console\Commands;

use App\Models\BridgeEvent;
use App\Models\BridgeJti;
use App\Models\BridgeTicket;
use Illuminate\Console\Command;

class BridgePurge extends Command
{
    protected $signature = 'bridge:purge {--days= : 事件保留天数（默认 BRIDGE_EVENT_KEEP_DAYS）}';

    protected $description = '清理过期的 assertion jti、一次性 ticket 与过旧的事件记录';

    public function handle(): int
    {
        $now = now();
        $jti = BridgeJti::query()->where('expires_at', '<', $now->copy()->subMinutes(10))->delete();
        $tickets = BridgeTicket::query()->where('expires_at', '<', $now->copy()->subMinutes(10))->delete();
        $days = (int) ($this->option('days') ?: config('bridge.event_keep_days', 90));
        $events = $days > 0 ? BridgeEvent::query()->where('received_at', '<', $now->copy()->subDays($days))->delete() : 0;
        $this->info("purged: jti={$jti} tickets={$tickets} events={$events}");

        return self::SUCCESS;
    }
}
