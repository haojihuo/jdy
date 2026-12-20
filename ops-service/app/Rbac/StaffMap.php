<?php

namespace App\Rbac;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「不能自审」按 staff_id 判断用的映射文件（Y1-权限点.md §6；packages/jdy-ops-client 的 SameStaff 读它）：
 *   {"v":1,"at":"…","users":{"<user_id>":<staff_id>},"off":[<user_id>…],"people":{"<user_id>":"<证件摘要前 24 位>"}}
 * 只有 id 和不可逆的摘要；users 含停用 / 离职的员工（判断「是不是同一人」与在职无关），off 是其中不能再审核的；
 * people 是登记过证件的员工（R18 / S13-2：两人审核按「人」判断，摘要相同 = 同一个人，没有的不能参加两人审核）。
 * past（R18 第二包补丁）："<user_id>":["<以前换掉的证件摘要前 24 位>",…]，读的一方把「现在的 + 以前的」有交集的两个账号当同一个人。
 * 员工新增、启用、停用、离职时在本机立即重写；每台机器的 cron 每分钟从库里重写一次（ops:write-staff-map），所以别的机器最多晚约 1 分钟。
 * 库连不上时不写：文件越过 SameStaff::MAX_AGE（30 分钟）后各服务当作没有，双审一律拒绝。原子写（临时文件 + rename），0644。
 */
final class StaffMap
{
    /** @return array{v: int, at: string, users: array<string, int>, off: list<int>, people: array<string, string>} */
    public static function build(): array
    {
        $users = $off = $people = $past = [];
        $hist = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('ops_staff_identity_history')) {
            foreach (DB::table('ops_staff_identity_history')->orderBy('id')->get(['staff_id', 'digest']) as $h) {
                $hist[(int) $h->staff_id][] = (string) $h->digest;
            }
        }
        foreach (DB::table('ops_staff')->orderBy('id')->get(['id', 'linked_user_id', 'status', 'expires_at', 'identity_digest']) as $s) {
            $users[(string) (int) $s->linked_user_id] = (int) $s->id;
            $k = Identity::personKey($s->identity_digest);
            if ($k !== null) {
                $people[(string) (int) $s->linked_user_id] = $k;
            }
            // R18 第二包补丁：以前换下来的证件
            $old = array_values(array_unique(array_filter(array_map(fn ($d) => Identity::personKey($d), $hist[(int) $s->id] ?? []), fn ($x) => $x !== null && $x !== $k)));
            if ($old !== []) {
                $past[(string) (int) $s->linked_user_id] = array_slice($old, 0, 50);
            }
            if (Directory::inactiveReason($s) !== null) {
                $off[] = (int) $s->linked_user_id;
            }
        }

        return ['v' => 1, 'at' => now()->toIso8601String(), 'users' => $users, 'off' => $off, 'people' => $people, 'past' => $past];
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
            $json = json_encode(['v' => 1, 'at' => $map['at'], 'users' => (object) $map['users'], 'off' => $map['off'], 'people' => (object) $map['people'],
                'past' => (object) $map['past']], JSON_UNESCAPED_SLASHES);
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
