<?php

namespace App\Modules\Govern\Console;

use App\Modules\Govern\Services\GovernSweep;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class GovernSweepCommand extends Command
{
    protected $signature = 'market:govern-sweep {--execute-deletes : 真的删除到期的商品（只写删除标记，可以找回）；还要数据库开关打开、并写明允许的商品编号}
        {--report : 只列现在有哪些限制、待删除、已删除和没结束的单，什么都不做（退回程序前先看这个）}';

    protected $description = '商品处理单到期、紧急暂停到期、到期删除（默认只列清单）、卡住的单、提醒';

    public function handle(GovernSweep $sweep): int
    {
        $out = $this->option('report') ? $this->report() : $sweep->run((bool) $this->option('execute-deletes'));
        $this->line((string) json_encode($out, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /** 退回旧程序后，这些都不会再自动处理，旧程序也不认：先列出来给人看 */
    private function report(): array
    {
        $hold = fn (string $kind) => DB::table('mkt_product_holds')->where('status', 'ACTIVE')->where('kind', $kind)->orderBy('product_id')->pluck('product_id')->all();

        return ['已删除的商品' => DB::table('mkt_products')->whereNotNull('deleted_at')->orderBy('id')->pluck('id')->all(), '下架限制' => $hold('OFF'), '暂停限制' => $hold('PAUSE'),
            '等待删除' => $hold('DELETE'), '紧急暂停中' => $hold('EMERGENCY'), '没结束的单' => DB::table('mkt_dual_reviews')->whereNotNull('product_id')->whereIn('status', ['PENDING', 'EXECUTING'])->orderBy('id')->pluck('id')->all(),
            '没处理的申诉' => DB::table('mkt_product_appeals')->where('status', 'OPEN')->orderBy('id')->pluck('id')->all()];
    }
}
