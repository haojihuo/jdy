<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Events\PartnerEvents;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 重派事件：监听器失败（FAILED）或进程中途退出没派发（PENDING 超过 5 分钟）的事件。
 * 最多 10 次，间隔按次数拉长；监听器必须按 event_uid 幂等。
 */
final class EventsRetryCommand extends Command
{
    protected $signature = 'partner:events-retry {--limit=100}';

    protected $description = '重派失败的合作伙伴事件';

    public function handle(): int
    {
        $this->line(json_encode(self::retry((int) $this->option('limit'))));

        return self::SUCCESS;
    }

    /** @return array{retried:int} */
    public static function retry(int $limit = 100): array
    {
        $rows = DB::table('pt_events')
            ->where(fn ($q) => $q->where('status', 'FAILED')->orWhere(fn ($q2) => $q2->where('status', 'PENDING')->where('created_at', '<', now()->subMinutes(5))))
            ->where('tries', '<', 10)->orderBy('id')->limit($limit)->get();
        $n = 0;
        foreach ($rows as $row) {
            // 第 n 次失败后至少隔 n² 分钟再试
            $tries = (int) $row->tries;
            if ($row->status === 'FAILED' && $row->dispatched_at !== null && now()->subMinutes($tries * $tries)->lt($row->dispatched_at)) {
                continue;
            }
            PartnerEvents::redispatch($row);
            $n++;
        }

        return ['retried' => $n];
    }
}
