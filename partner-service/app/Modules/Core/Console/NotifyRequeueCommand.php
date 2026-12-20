<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Services\NotifyDefaults;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 把发送失败的站内通知放回队列（由 partner:notify-dispatch 在下一分钟发出）。
 *   php artisan partner:notify-requeue 71 79 90            只列出会怎么处理，不改数据
 *   php artisan partner:notify-requeue 71 79 90 --execute  真的放回队列
 * 不补：不是失败状态的、不是站内信的、超过 --max-age-hours（默认 24）小时的旧通知、这个人已经收到过同一件事的。
 */
final class NotifyRequeueCommand extends Command
{
    protected $signature = 'partner:notify-requeue {ids* : pt_notify_outbox 的编号} {--max-age-hours=24} {--execute}';

    protected $description = '补发失败的站内通知（默认只预览）';

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $since = now()->subHours(max(1, (int) $this->option('max-age-hours')));
        $seen = [];
        foreach (array_unique(array_map('intval', (array) $this->argument('ids'))) as $id) {
            $row = DB::table('pt_notify_outbox')->where('id', $id)->first();
            $key = $row === null ? '' : implode('|', [$row->event, $row->company_id, $row->user_id, $row->vars]);
            $skip = match (true) {
                $row === null => '没有这条通知',
                $row->status !== 'FAILED' => '不是失败状态（'.$row->status.'）',
                $row->channel !== 'inbox' || (int) $row->user_id <= 0 => '只补发给个人的站内信',
                Carbon::parse($row->created_at)->lt($since) => '已经过时（'.$row->created_at.'）',
                isset($seen[$key]) || $this->received($row) => '这个人已经收到过同一件事',
                default => null,
            };
            $this->line($id.'  '.($skip !== null ? '不补：'.$skip : ($execute ? '放回队列：' : '可补：').NotifyDefaults::complete($row)[0]));
            if ($skip !== null) {
                continue;
            }
            $seen[$key] = true;
            if ($execute) {
                DB::table('pt_notify_outbox')->where('id', $id)->where('status', 'FAILED')
                    ->update(['status' => 'PENDING', 'tries' => 0, 'next_at' => now(), 'updated_at' => now()]);
            }
        }
        if (! $execute) {
            $this->line('以上只是预览。确认后加 --execute 再执行一次。');
        }

        return self::SUCCESS;
    }

    /** 同一件事（同事件、同变量，前后 10 分钟内产生）这个人已经有一条发成功或正在发的；一人兼多个角色时会有好几条 */
    private function received(object $row): bool
    {
        $at = Carbon::parse($row->created_at);
        $vars = json_decode((string) $row->vars, true);

        return DB::table('pt_notify_outbox')->where('id', '!=', $row->id)->where('event', $row->event)->where('channel', 'inbox')
            ->where('company_id', $row->company_id)->where('user_id', $row->user_id)->whereIn('status', ['SENT', 'PENDING'])
            ->whereBetween('created_at', [$at->copy()->subMinutes(10), $at->copy()->addMinutes(10)])->pluck('vars')
            ->contains(static fn ($v) => json_decode((string) $v, true) == $vars);
    }
}
