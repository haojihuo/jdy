<?php

namespace App\Domain\SystemApps\Jdy2Close;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** 平台「留底管理」的列表（契约 product/60 §3.2）。只读目录；列表打开时顺手补几条没对齐的。 */
final class TrashList
{
    private const REPAIR_COMPANIES = 5;

    /** 页面上的日期、「还剩几天」都按北京时间的日历天算；库里存 UTC */
    private const TZ = 'Asia/Shanghai';

    public function __construct(private readonly TrashIndex $index) {}

    /**
     * recovering：正在走找回审批的「企业号:留底号」，由 custops 传进来，用来筛 RECOVERING。
     *
     * @param  array<string, mixed>  $in
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function page(array $in): array
    {
        $v = Validator::make($in, [
            'company' => 'nullable|string|max:100', 'name' => 'nullable|string|max:100', 'deleted_by' => 'nullable|string|max:100',
            'deleted_from' => 'nullable|date', 'deleted_to' => 'nullable|date',
            'days_left_min' => 'nullable|integer|min:-3650|max:3650', 'days_left_max' => 'nullable|integer|min:-3650|max:3650',
            'status' => 'nullable|in:KEPT,RECOVERING,RECOVERED,PURGING,PURGED', 'recovering' => 'nullable|string|max:20000',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100',
            'sort' => 'nullable|in:expires_at,-expires_at,deleted_at,-deleted_at',
        ])->validate();
        foreach (DB::table(TrashIndex::TABLE)->where('oss_synced', false)->distinct()->limit(self::REPAIR_COMPANIES)->pluck('company_id') as $cid) {
            $this->index->repair((int) $cid);
        }

        $q = $this->base();
        if (($s = trim((string) ($v['company'] ?? ''))) !== '') {
            $q->where(static fn ($w) => $w->where('c.name', 'like', self::like($s))->orWhere('c.code', $s)->when(ctype_digit($s), static fn ($x) => $x->orWhere('i.company_id', (int) $s)));
        }
        if (($s = trim((string) ($v['name'] ?? ''))) !== '') {
            $q->where('i.name', 'like', self::like($s));
        }
        if (($s = trim((string) ($v['deleted_by'] ?? ''))) !== '') {
            $q->where(static fn ($w) => $w->where('i.deleted_by_name', 'like', self::like($s))->when(ctype_digit($s), static fn ($x) => $x->orWhere('i.deleted_by', (int) $s)));
        }
        isset($v['deleted_from']) && $q->where('i.deleted_at', '>=', Carbon::parse($v['deleted_from'], self::TZ)->utc());
        // 只给日期的，当天整天都算
        isset($v['deleted_to']) && $q->where('i.deleted_at', '<=', (strlen((string) $v['deleted_to']) <= 10 ? Carbon::parse($v['deleted_to'], self::TZ)->endOfDay() : Carbon::parse($v['deleted_to'], self::TZ))->utc());
        $today = now(self::TZ)->startOfDay();
        isset($v['days_left_min']) && $q->where('i.expires_at', '>=', $today->copy()->addDays((int) $v['days_left_min'])->utc());
        isset($v['days_left_max']) && $q->where('i.expires_at', '<', $today->copy()->addDays((int) $v['days_left_max'] + 1)->utc());
        if (in_array($status = $v['status'] ?? null, ['KEPT', 'RECOVERING'], true)) {
            $pairs = array_filter(explode(',', (string) ($v['recovering'] ?? '')), static fn (string $p): bool => preg_match('/^\d+:\d+$/', $p) === 1);
            // 正在走找回审批的单独算一种，不混在「留底中」里
            $q->where('i.status', 'KEPT')->{$status === 'KEPT' ? 'whereNot' : 'where'}(static function ($w) use ($pairs): void {
                $w->whereRaw('1 = 0');
                foreach ($pairs as $p) {
                    [$c, $t] = explode(':', $p);
                    $w->orWhere(static fn ($x) => $x->where('i.company_id', (int) $c)->where('i.trash_id', (int) $t));
                }
            });
        } elseif ($status !== null) {
            $q->where('i.status', $status);
        }

        $per = (int) ($v['per_page'] ?? 20);
        $page = (int) ($v['page'] ?? 1);
        $total = (clone $q)->count();
        $sort = (string) ($v['sort'] ?? 'expires_at');
        $rows = $q->orderBy('i.'.ltrim($sort, '-'), $sort[0] === '-' ? 'desc' : 'asc')->orderBy('i.id')->forPage($page, $per)->get();

        return ['items' => $rows->map(self::present(...))->all(), 'total' => $total, 'page' => $page, 'per_page' => $per];
    }

    /** @return array<string, mixed>|null */
    public function one(int $companyId, int $trashId): ?array
    {
        $row = $this->base()->where('i.company_id', $companyId)->where('i.trash_id', $trashId)->first();

        return $row === null ? null : self::present($row);
    }

    private function base(): Builder
    {
        return DB::table(TrashIndex::TABLE.' as i')->leftJoin('companies as c', 'c.id', '=', 'i.company_id')->select(['i.*', 'c.name as company_name', 'c.code as company_code']);
    }

    /** @return array<string, mixed> */
    private static function present(object $r): array
    {
        $expires = Carbon::parse($r->expires_at)->tz(self::TZ);
        $int = static fn (mixed $x): ?int => $x === null ? null : (int) $x;

        return [
            'trash_id' => (int) $r->trash_id, 'company_id' => (int) $r->company_id, 'company_name' => $r->company_name, 'company_code' => $r->company_code,
            'system_id' => (int) $r->system_id, 'name' => $r->name, 'deleted_by' => $int($r->deleted_by), 'deleted_by_name' => $r->deleted_by_name,
            'deleted_at' => Carbon::parse($r->deleted_at)->tz(self::TZ)->toIso8601String(), 'expires_at' => $expires->toIso8601String(),
            'days_left' => (int) round(now(self::TZ)->startOfDay()->diffInDays($expires->copy()->startOfDay(), false)),
            'column_count' => (int) $r->column_count, 'form_count' => (int) $r->form_count, 'record_count' => (int) $r->record_count,
            'file_count' => $int($r->file_count), 'file_bytes' => $int($r->file_bytes), 'status' => $r->status,
        ];
    }

    private static function like(string $s): string
    {
        return '%'.addcslashes($s, '%_\\').'%';
    }
}
