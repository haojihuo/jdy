<?php

namespace App\Billing\Release;

use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** 运行状态（单行）：暂停、时钟保护、最近一次巡检。 */
final class Runtime
{
    /** 两次巡检隔了这么久就当时钟可能不对，要人看过再继续 */
    private const MAX_GAP_HOURS = 72;

    public function row(): object
    {
        return DB::table('rel_runtime')->where('id', 1)->first() ?? throw new \RuntimeException('rel_runtime 没有初始化');
    }

    /** 现在能不能动客户的状态；null = 可以 */
    public function blocked(): ?string
    {
        $r = $this->row();

        return match (true) {
            (bool) $r->paused => '已暂停：'.($r->paused_reason ?? ''),
            $r->clock_alert !== null => (string) $r->clock_alert,
            default => null,
        };
    }

    /** 时钟保护：时间倒退，或离上次太久 → 记告警，等平台人员确认（§3）。返回告警文字，正常返回 null */
    public function checkClock(): ?string
    {
        $r = $this->row();
        if ($r->clock_alert !== null) {
            return (string) $r->clock_alert;
        }
        if ($r->last_tick_at === null) {
            return null;
        }
        $last = Day::at($r->last_tick_at);
        $now = Day::now();
        $why = match (true) {
            $now->lt($last->subMinutes(5)) => '服务器时间比上次巡检还早',
            $now->gt($last->addHours(self::MAX_GAP_HOURS)) => '离上次巡检超过 3 天',
            default => null,
        };
        if ($why === null) {
            return null;
        }
        $msg = $why.'（上次 '.$last->format('Y-m-d H:i').'，本次 '.$now->format('Y-m-d H:i').'），已停止自动处理，请平台人员确认';
        DB::table('rel_runtime')->where('id', 1)->update(['clock_alert' => mb_substr($msg, 0, 190), 'updated_at' => now()]);
        Events::add(0, 'CLOCK_ALERT', null, null, ['message' => $msg]);

        return $msg;
    }

    /** 还有停用中、清除中、已清除的企业，网关闸门却没开着（他们又能进系统），或附件网址又会签了：要告警 */
    public function checkGateway(ReleaseGates $gates): ?string
    {
        $n = DB::table('rel_cases')->where('scope', 'COMPANY')->whereIn('status', ['KEPT', 'PURGING', 'PURGED'])->count();
        [$gate, $link] = $n === 0 ? [null, null] : $gates->gateways();
        $bad = array_filter([$gate === null ? null : '网关停用闸门没有开着（'.$gate.'），请马上打开', $link === null ? null : '网关还会给他们签附件网址（'.$link.'），请马上处理']);
        $alert = $bad === [] ? null : mb_substr('有 '.$n.' 家企业已停用或已清除，但'.implode('；', $bad), 0, 190);
        if ($gate !== null) {
            Log::error('release.gateway_hold_off', ['cases' => $n, 'reason' => $gate]);
        }
        if ($link !== null) {
            Log::error('release.link_hold_off', ['cases' => $n, 'reason' => $link]);
        }
        DB::table('rel_runtime')->where('id', 1)->update(['gateway_alert' => $alert]);

        return $alert;
    }

    public function stamp(): void
    {
        DB::table('rel_runtime')->where('id', 1)->update(['last_tick_at' => now(), 'updated_at' => now()]);
    }

    /** 一个人就能暂停，立即生效 */
    public function pause(int $operator, string $reason): void
    {
        DB::table('rel_runtime')->where('id', 1)->update([
            'paused' => true, 'paused_by' => $operator, 'paused_reason' => mb_substr($reason, 0, 500), 'updated_at' => now(),
        ]);
        Events::add(0, 'PAUSED_ALL', null, null, ['reason' => $reason], 'user:'.$operator);
    }

    /** 恢复运行要双人批准，由 custops 批完再调；顺带确认时钟告警 */
    public function resume(int $submittedBy, int $approvedBy, string $reason, int $requestId): void
    {
        self::twoPersons($submittedBy, $approvedBy);
        // 同一张单重放：之后可能又有人按了暂停，不能再恢复一次
        if (DB::table('rel_events')->where('action', 'RESUMED_ALL')->where('detail->request_id', $requestId)->exists()) {
            return;
        }
        DB::table('rel_runtime')->where('id', 1)->update([
            'paused' => false, 'paused_by' => null, 'paused_reason' => null, 'clock_alert' => null, 'last_tick_at' => now(), 'updated_at' => now(),
        ]);
        Events::add(0, 'RESUMED_ALL', null, null, ['reason' => $reason, 'submitted_by' => $submittedBy, 'request_id' => $requestId], 'user:'.$approvedBy);
    }

    public static function twoPersons(int $submittedBy, int $approvedBy): void
    {
        if ($submittedBy <= 0 || $approvedBy <= 0 || $submittedBy === $approvedBy) {
            throw BillingException::invalid('TWO_PERSON_REQUIRED', '发起人和批准人必须是两个人');
        }
    }
}
