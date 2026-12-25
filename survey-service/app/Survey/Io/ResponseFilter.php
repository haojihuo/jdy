<?php

namespace App\Survey\Io;

use App\Models\Survey;
use App\Survey\PrivacyDigest;
use App\Survey\VersionBook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;

/** 答卷筛选：明细列表和导出共用一套，页面上看到几份就导出几份 */
final class ResponseFilter
{
    public const MAX_IDS = 200;

    /** @param  HasMany<\App\Models\SurveyResponse, Survey>|Builder<\App\Models\SurveyResponse>  $q */
    public static function apply(HasMany|Builder $q, Request $r, Survey $survey): HasMany|Builder
    {
        $kw = trim((string) $r->query('keyword', ''));
        if ($kw !== '') {
            $like = '%'.addcslashes($kw, '%_\\').'%';
            // 匿名答卷的 IP 搜不到：能搜就等于能看。比对码也不参与搜索
            $q->where(fn ($w) => $w->where('user_name', 'like', $like)->orWhere('search_text', 'like', $like)
                ->orWhere(fn ($x) => $x->whereNotNull('user_id')->where('ip', 'like', $like)->where('ip', 'not like', PrivacyDigest::PREFIX.'%')));
        }
        foreach (['from' => ['>=', ' 00:00:00'], 'to' => ['<=', ' 23:59:59']] as $k => [$op, $time]) {
            $d = (string) $r->query($k, '');
            if ($d === '') {
                continue;
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new IoException('VALIDATION_FAILED', '日期格式要是 2026-01-31 这样');
            }
            $q->where('submitted_at', $op, $d.$time);
        }
        $passed = (string) $r->query('passed', '');
        if ($passed === '1' || $passed === '0') {
            // 及格线按答卷提交时那一版算，和导出里的「是否及格」一致
            $versions = $survey->responses()->reorder()->distinct()->pluck('version')->map(fn ($v) => (int) $v)->all();
            $book = new VersionBook($survey, $versions);
            $q->whereNotNull('score')->where(function ($w) use ($versions, $book, $passed): void {
                $w->whereRaw('1 = 0');
                foreach ($versions as $v) {
                    $w->orWhere(fn ($x) => $x->where('version', $v)->where('score', $passed === '1' ? '>=' : '<', $book->passScore($v)));
                }
            });
        }

        return $q;
    }

    /** 选中的答卷编号；没带 = null @return list<int>|null */
    public static function ids(Request $r): ?array
    {
        $raw = $r->query('ids');
        if ($raw === null || $raw === '') {
            return null;
        }
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        if (count($list) > self::MAX_IDS) {
            throw new IoException('VALIDATION_FAILED', '一次最多选 '.self::MAX_IDS.' 份，更多请用筛选');
        }
        $ids = array_values(array_unique(array_filter(array_map(fn ($x) => is_scalar($x) && ctype_digit(trim((string) $x)) ? (int) $x : 0, $list))));
        if ($ids === []) {
            throw new IoException('VALIDATION_FAILED', '没有选中答卷');
        }

        return $ids;
    }
}
