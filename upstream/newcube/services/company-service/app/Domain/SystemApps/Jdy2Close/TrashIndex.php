<?php

namespace App\Domain\SystemApps\Jdy2Close;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台看的留底目录（中心库）和保留期设置（契约 product/60 §2.2）。
 * 真相在企业库 jdy2_system_trash：企业库改完以后调 push() 抄一份过来；抄不成不影响删除 / 找回本身，之后由 repair() 补。
 */
class TrashIndex
{
    public const TABLE = 'jdy2_system_trash_index';

    private const COPY = ['system_id', 'name', 'deleted_by', 'deleted_by_name', 'deleted_at', 'expires_at', 'column_count', 'form_count', 'record_count', 'file_count', 'file_bytes', 'status'];

    public function __construct(private readonly OssTrash $oss, private readonly TenantConnectionManager $tenants) {}

    public function months(): int
    {
        try {
            $m = DB::table('jdy2_system_trash_settings')->orderByDesc('id')->value('months');
        } catch (Throwable $e) {
            Log::warning('jdy2.system_close.settings_failed', ['error' => class_basename($e)]);
            $m = null;
        }
        $m = (int) ($m ?? config('jdy2_system_close.trash_months', 6));

        return $m >= 1 && $m <= 60 ? $m : 6;
    }

    /** @return array{months: int, reason: string|null, updated_at: string|null} 现在的保留期，和最后一次是为什么改的 */
    public function settings(): array
    {
        $row = DB::table('jdy2_system_trash_settings')->orderByDesc('id')->first();

        return ['months' => $this->months(), 'reason' => $row?->reason, 'updated_at' => $row === null ? null : Carbon::parse($row->created_at)->tz('Asia/Shanghai')->toIso8601String()];
    }

    /** 只影响以后删除的；每改一次留一行 */
    public function setMonths(int $months, ?int $userId, string $reason): void
    {
        DB::table('jdy2_system_trash_settings')->insert(['months' => $months, 'updated_by' => $userId, 'reason' => mb_substr($reason, 0, 500), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** 把企业库里这条留底抄到目录，并告诉附件服务。调用时企业连接已经切好。不抛错。 */
    public function push(int $companyId, int $trashId): void
    {
        try {
            $tenant = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
            $row = $tenant->table('jdy2_system_trash')->where('id', $trashId)->first();
            if ($row === null) {
                return;
            }
            $gone = in_array((string) $row->status, SystemLifecycle::GONE, true);
            $n = $this->oss->mark($companyId, (int) $row->system_id, $gone);
            if ($n !== null && $row->file_count === null && $gone) {
                $tenant->table('jdy2_system_trash')->where('id', $trashId)->update($n);
                [$row->file_count, $row->file_bytes] = [$n['file_count'], $n['file_bytes']];
            }
            DB::table(self::TABLE)->updateOrInsert(['company_id' => $companyId, 'trash_id' => $trashId],
                array_intersect_key((array) $row, array_flip(self::COPY)) + ['oss_synced' => $n !== null, 'created_at' => $row->created_at, 'updated_at' => now()]);
        } catch (Throwable $e) {
            Log::error('jdy2.system_close.index_failed', ['company_id' => $companyId, 'trash_id' => $trashId, 'error' => class_basename($e)]);
        }
    }

    /**
     * 补齐一家企业：目录里缺的、状态对不上的、附件服务没说成的。返回补了几条。
     */
    public function repair(int $companyId): int
    {
        $this->tenants->configureMysql($companyId);
        $have = DB::table(self::TABLE)->where('company_id', $companyId)->get()->keyBy('trash_id');
        $n = 0;
        foreach (DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table('jdy2_system_trash')->orderBy('id')->get(['id', 'status', 'expires_at']) as $t) {
            $i = $have->get($t->id);
            if ($i === null || ! $i->oss_synced || $i->status !== $t->status || (string) $i->expires_at !== (string) $t->expires_at) {
                $this->push($companyId, (int) $t->id);
                $n++;
            }
        }

        return $n;
    }
}
