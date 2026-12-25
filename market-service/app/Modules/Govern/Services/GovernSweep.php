<?php

namespace App\Modules\Govern\Services;

use App\Modules\Core\Services\DualReview;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 每分钟一次（契约 61 §9）。每一行单独处理、单独接异常，一个商品出错不影响别的；
 * 动手前都在锁里重新核对状态，所以重复跑、两个进程同时跑、中途被杀再跑，结果都一样。
 */
final class GovernSweep
{
    private const STUCK_MINUTES = 10;

    public function __construct(private readonly ProductRequests $requests, private readonly Emergency $emergency, private readonly DueDeletion $due, private readonly GovernNotifier $notify) {}

    /** @return array<string, mixed> */
    public function run(bool $executeDeletes = false): array
    {
        $n = ['expired' => 0, 'resumed' => 0, 'kept' => 0, 'deleted' => 0, 'stuck' => 0, 'healed' => 0, 'reminded' => 0, 'errors' => 0, 'due_deletes' => []];
        $each = function (iterable $rows, string $what, callable $fn) use (&$n): void {
            foreach ($rows as $x) {
                try {
                    $fn($x);
                } catch (Throwable $e) {
                    $n['errors']++;
                    Log::warning('govern.sweep_failed', ['step' => $what, 'id' => is_object($x) ? $x->id : $x, 'error' => $e->getMessage()]);
                }
            }
        };
        $ts = Clock::ts();

        // 1. 处理单到期（商品处理单、以及别的动作里自己设了有效期的）
        $each(DB::table('mkt_dual_reviews')->where('status', 'PENDING')->whereNotNull('expires_at')->where('expires_at', '<=', $ts)->orderBy('id')->limit(200)->get(['id', 'product_id']), 'expire',
            function ($x) use (&$n) {
                ($x->product_id !== null ? $this->requests->expire((int) $x->id) : app(DualReview::class)->expire((int) $x->id)) && $n['expired']++;
            });

        // 2. 紧急暂停：到期，或随附的单子已经有结果但当时没恢复成的
        $each(DB::table('mkt_product_holds as h')->leftJoin('mkt_dual_reviews as v', 'v.id', '=', 'h.review_id')->where('h.status', 'ACTIVE')->where('h.kind', 'EMERGENCY')
            ->where(fn ($w) => $w->where('h.until_at', '<=', $ts)->orWhereIn('v.status', ['REJECTED', 'WITHDRAWN', 'EXPIRED', 'STALE', 'EXECUTED']))->orderBy('h.id')->limit(200)->pluck('h.product_id'), 'emergency',
            function ($pid) use (&$n) {
                match ($this->emergency->release((int) $pid)) {
                    'RESUMED' => $n['resumed']++, 'KEPT' => $n['kept']++, default => null
                };
            });

        // 3. 删除到期：默认只列清单。真执行要同时满足：命令带参数、开关打开、编号在允许名单里（名单空 = 一个都不删）
        $ok = $executeDeletes && GovernSwitch::on('delete_enabled') ? GovernSwitch::onlyIds() : [];
        $left = [];
        $each($this->due->due(), 'delete', function ($h) use (&$n, &$left, $ok) {
            $why = '只列清单';
            if (in_array((int) $h->product_id, $ok, true)) {
                try {
                    $this->due->run($h, null)['already'] || $n['deleted']++;

                    return;
                } catch (MarketException $e) {
                    $why = $e->getMessage();
                }
            }
            $left[] = ['product_id' => (int) $h->product_id, 'review_id' => (int) $h->review_id, 'delete_due_at' => $h->delete_due_at, 'why' => $why];
        });
        $n['due_deletes'] = $left;
        if ($left !== []) {
            $this->notify->platform('govern.delete.due', '有 '.count($left).' 个商品到期待删除', '请到「待我处理」核对后执行删除，或处理伙伴的申诉。', 'gdd:'.Clock::today(), GovernNotifier::ADMIN_TODO.'?tab=due_delete');
        }
        // 紧急删除的商品当时就已经删了，申诉期一过只收尾（停止安装继续有效）
        $each(DB::table('mkt_product_holds as h')->join('mkt_products as p', 'p.id', '=', 'h.product_id')->where('h.kind', 'DELETE')->where('h.status', 'ACTIVE')->whereNotNull('p.deleted_at')->where('h.delete_due_at', '<=', $ts)
            ->whereNotExists(fn ($s) => $s->selectRaw('1')->from('mkt_product_appeals as a')->whereColumn('a.hold_id', 'h.id')->where('a.status', 'OPEN'))->get(['h.*']), 'delete_close', fn ($h) => $this->due->run($h, null));

        // 4. 卡在「执行中」：程序中途死掉留下的。旧动作只提醒，不动
        $each(DB::table('mkt_dual_reviews')->where('status', 'EXECUTING')->where('updated_at', '<=', Clock::ts(Clock::now()->subMinutes(self::STUCK_MINUTES)))->limit(100)->get(), 'stuck', function ($v) use (&$n) {
            if ($v->product_id === null) {
                $this->notify->platform('govern.request.stuck', '有一张审批单卡在执行中', '单号 '.$v->id.'，请联系技术人员核对后处理。', 'gst:'.$v->id);

                return;
            }
            $hit = DB::table('mkt_dual_reviews')->where('id', $v->id)->where('status', 'EXECUTING')->update(['status' => 'FAILED', 'result' => Clock::json(['error' => '执行中断，请核对商品状态后重新发起']), 'reviewed_at' => now(), 'open_key' => null, 'guard_key' => null, 'updated_at' => now()]);
            if ($hit === 1) {
                $n['stuck']++;
                DualReview::closed($v, 'FAILED');
                $this->requests->tellRequester($v, 'FAILED', '执行中断，请核对商品状态');
            }
        });

        // 5. 自愈：退回旧程序期间结束的单，旧程序不会清 guard_key，会挡住新单
        $n['healed'] = DB::table('mkt_dual_reviews')->whereNotNull('guard_key')->whereNotIn('status', ['PENDING', 'EXECUTING'])->update(['guard_key' => null, 'open_key' => null]);

        // 6. 快到期提醒（各一次）；申诉放了 3 天以上每天一次
        $each(DB::table('mkt_dual_reviews')->where('status', 'PENDING')->whereNotNull('product_id')->whereNull('reminded_at')->where('expires_at', '>', $ts)
            ->where(fn ($w) => $w->where(fn ($a) => $a->where('urgent', 0)->where('expires_at', '<=', Clock::ts(Clock::now()->addHours(24))))->orWhere(fn ($a) => $a->where('urgent', 1)->where('expires_at', '<=', Clock::ts(Clock::now()->addHours(6)))))
            ->limit(200)->get(), 'remind', function ($v) use (&$n) {
                if (DB::table('mkt_dual_reviews')->where('id', $v->id)->where('status', 'PENDING')->whereNull('reminded_at')->update(['reminded_at' => now()]) === 1) {
                    $n['reminded']++;
                    $t = DB::table('mkt_products')->where('id', $v->product_id)->value('title');
                    $this->notify->platform('govern.request.remind', '商品「'.$t.'」的「'.Actions::label($v->action).'」快过期了', '请在 '.Disposals::day($v->expires_at).' 前处理，过期自动作废。', 'grr:'.$v->id, GovernNotifier::ADMIN_TODO.'?id='.$v->id);
                }
            });
        $late = DB::table('mkt_product_appeals')->where('status', 'OPEN')->where('created_at', '<=', Clock::ts(Clock::now()->subDays(3)))->count();
        $late > 0 && $this->notify->platform('govern.appeal.remind', '有 '.$late.' 条伙伴申诉超过 3 天没处理', '有申诉的商品不会到期删除，请尽快处理。', 'gapr:'.Clock::today(), GovernNotifier::ADMIN_TODO.'?tab=appeals');

        return $n;
    }
}
