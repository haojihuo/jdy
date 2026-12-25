<?php

namespace App\Docgen\Auto;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * 排队的公平：企业之间轮流取（这次从上次取过的那家的下一家开始，一家一条），审批触发和手工的先于「表单提交后」的。
 * 轮到哪家记在缓存里，worker 每分钟重启也接得上；缓存丢了只是从头轮起，不会漏。
 */
final class Turns
{
    /** 先做的那一类连着取了这么多条以后，让「表单提交后」的取一条，免得永远轮不到 */
    public const YIELD_AFTER = 10;

    /**
     * $query 已经限好了状态和类别；返回轮到的那家企业最早的一条（只有 id、company_id）。
     * $within：同一家企业里按哪一列排先后。
     */
    public static function next(Builder $query, string $queue, string $within = 'id'): ?Model
    {
        $key = 'docgen:turn:'.$queue;
        $last = (int) Cache::get($key, 0);
        $first = static fn (Builder $q): ?Model => $q->orderBy('company_id')->when($within !== 'id', static fn (Builder $w): Builder => $w->orderBy($within))->orderBy('id')->first(['id', 'company_id']);
        $row = $first((clone $query)->where('company_id', '>', $last)) ?? ($last > 0 ? $first((clone $query)->where('company_id', '<=', $last)) : null);
        if ($row !== null) {
            Cache::forever($key, (int) $row->company_id);
        }

        return $row;
    }

    /**
     * 轮到的那一条，认领下来（盖上 locked_at）。$ready 每次给一个限好「能认领」的新查询。
     *
     * @param  callable(): Builder  $ready
     */
    public static function claim(callable $ready, string $queue): ?Model
    {
        for ($try = 0; $try < 5; $try++) {
            $next = self::next($ready(), $queue);
            if ($next === null) {
                return null;
            }
            // 条件更新：几个 worker 看中同一条，只有一个改得到，别的换下一条
            if ($ready()->whereKey($next->id)->update(['locked_at' => now(), 'updated_at' => now()]) === 1) {
                return $next::acrossCompanies()->whereKey($next->id)->first();
            }
        }

        return null;
    }
}
