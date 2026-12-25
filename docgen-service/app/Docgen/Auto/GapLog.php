<?php

namespace App\Docgen\Auto;

use App\Docgen\Rules\RuleConfig;
use App\Models\DgRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 自动化关过的那段时间。彻底关掉（不是暂停）期间表单服务不留提交记录，重新打开也补不回来，
 * 所以要记下来告诉管理员：从几点到几点提交的单子没有执行。每家企业只留最近一段（dg_event_cursors.gap_*）。
 */
final class GapLog
{
    /** 提醒留多少天 */
    private const SHOW_DAYS = 30;

    /** worker 调：一分钟看一次。开关关着、又有启用着的「提交后」规则的企业，记下从什么时候关的 */
    public static function watch(): void
    {
        if (! Cache::add('docgen:submit:gap', 1, 60)) {
            return;
        }
        // 【跨企业】只读开着的「提交后」规则属于哪几家
        $active = DgRule::acrossCompanies()->where('status', DgRule::STATUS_ENABLED)->whereNotNull('auto_since')->get(['company_id', 'config'])
            ->filter(static fn (DgRule $r): bool => RuleConfig::onSubmit($r->config))
            ->pluck('company_id')->map(static fn ($id): int => (int) $id)->unique();
        $active->each(static function (int $companyId): void {
            if (! Automation::enabledFor($companyId)) {
                self::open($companyId);
            }
        });
        // 重新打开后，还有启用规则的企业由取数那边收尾；规则都停了的不会再去取，在这里收尾，不然页面一直写着「关闭」
        DB::table('dg_event_cursors')->whereNotNull('gap_from')->whereNull('gap_to')->pluck('company_id')
            ->filter(static fn ($id): bool => Automation::enabledFor((int) $id) && ! $active->contains((int) $id))
            ->each(static fn ($id) => self::close((int) $id));
    }

    public static function open(int $companyId): void
    {
        DB::table('dg_event_cursors')->insertOrIgnore(['company_id' => $companyId, 'after_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('dg_event_cursors')->where('company_id', $companyId)
            ->where(static fn ($q) => $q->whereNull('gap_from')->orWhereNotNull('gap_to'))
            ->update(['gap_from' => now(), 'gap_to' => null]);
    }

    /** 又取得到提交记录了 */
    public static function close(int $companyId): void
    {
        DB::table('dg_event_cursors')->where('company_id', $companyId)->whereNotNull('gap_from')->whereNull('gap_to')->update(['gap_to' => now()]);
    }

    /**
     * 自动化现在的样子，给设置页看。
     *
     * @return array{state: string, message: string, gap: array{from: string, to: string|null, message: string}|null}  state：on / paused / off
     */
    public static function state(int $companyId): array
    {
        $row = DB::table('dg_event_cursors')->where('company_id', $companyId)->first(['gap_from', 'gap_to']);
        $gap = null;
        if ($row?->gap_from !== null && ($row->gap_to === null || CarbonImmutable::parse($row->gap_to)->isAfter(now()->subDays(self::SHOW_DAYS)))) {
            $at = static fn (string $t): string => CarbonImmutable::parse($t)->format('Y-m-d H:i');
            $gap = [
                'from' => $at($row->gap_from), 'to' => $row->gap_to === null ? null : $at($row->gap_to),
                'message' => $row->gap_to === null
                    ? '自动化从 '.$at($row->gap_from).' 起关闭，期间提交的单子不会触发，重新打开后也不会补做'
                    : '自动化在 '.$at($row->gap_from).' 到 '.$at($row->gap_to).' 关闭过，这段时间提交的单子没有触发，也不会补做；请到执行记录里核对，需要的话手工处理',
            ];
        }
        $state = ! Automation::enabledFor($companyId) ? 'off' : (Automation::paused() ? 'paused' : 'on');

        return ['state' => $state, 'gap' => $gap, 'message' => match ($state) {
            'off' => '自动化现在是关闭的：规则虽然显示启用，但不会执行；关闭期间提交的单子，重新打开后也不会补做',
            'paused' => '自动化暂停中：提交的单子先记着，恢复以后会接着执行，不会漏',
            default => '',
        }];
    }
}
