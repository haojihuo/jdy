<?php

namespace App\Rbac;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「不能自审」按 staff_id 判断用的映射文件（Y1-权限点.md §6；packages/jdy-ops-client 的 SameStaff 读它）：
 *   {"v":1,"at":"…","users":{"<user_id>":<staff_id>}}
 * 只有 id，没有任何敏感信息；含停用 / 离职的员工（判断「是不是同一人」与在职无关）。
 * 员工新增 / 关联变动时重写，cron（ops:write-staff-map，每 5 分钟）兜底。原子写（临时文件 + rename），0644。
 */
final class StaffMap
{
    /** @return array{v: int, at: string, users: array<string, int>} */
    public static function build(): array
    {
        $users = [];
        foreach (DB::table('ops_staff')->orderBy('id')->get(['id', 'linked_user_id']) as $s) {
            $users[(string) (int) $s->linked_user_id] = (int) $s->id;
        }

        return ['v' => 1, 'at' => now()->toIso8601String(), 'users' => $users];
    }

    public static function write(?string $path = null): bool
    {
        $path = $path ?? (string) config('ops.staff_map_path', '');
        if ($path === '') {
            return false;
        }
        try {
            $dir = dirname($path);
            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                return false;
            }
            $map = self::build();
            $json = json_encode(['v' => 1, 'at' => $map['at'], 'users' => (object) $map['users']], JSON_UNESCAPED_SLASHES);
            $tmp = $path.'.tmp'.getmypid();
            if (@file_put_contents($tmp, $json) === false) {
                return false;
            }
            @chmod($tmp, 0644);

            return @rename($tmp, $path);
        } catch (Throwable $e) {
            Log::warning('ops.staff_map_write_failed', ['error' => class_basename($e)]);

            return false;
        }
    }
}
