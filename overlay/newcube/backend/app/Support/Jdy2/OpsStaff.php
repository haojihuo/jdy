<?php

namespace App\Support\Jdy2;

use Throwable;

/**
 * 网关内的「是不是同一员工」（overlay 新增文件，平台后台 Y1；语义同 packages/jdy-ops-client 的 SameStaff，网关不走 composer 引包）。
 * 读 ops-service 写的映射文件 {"v":1,"at":"…","users":{"<user_id>":<staff_id>},"off":[…],"people":{"<user_id>":"<证件摘要>"}}（config jdy2_ops.staff_map），
 * 同一进程内按 mtime 缓存。people 是另一位平台超管核对证件后登记的自然人；摘要相同 = 同一个人登记成了两位员工，没有摘要的不能发起或审核。
 * 超过 MAX_AGE 没更新算过期，当作没有。放行审核用 refusal()；sameStaff() 只回答「认不认得出是同一人」，false 不代表是两个人。永不抛异常。
 */
final class OpsStaff
{
    /** 映射多久没更新算过期（秒），和 SameStaff::MAX_AGE 一致 */
    public const MAX_AGE = 1800;

    /** @var array{path: string, mtime: int, at: int, users: array<int, int>, off: array<int, true>, people: array<int, string>}|null */
    private static ?array $cache = null;

    public static function staffOf(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }
        $sid = (self::load()['users'] ?? [])[$userId] ?? null;

        return is_int($sid) && $sid > 0 ? $sid : null;
    }

    public static function sameStaff(int $userA, int $userB): bool
    {
        if ($userA <= 0 || $userB <= 0) {
            return false;
        }
        if ($userA === $userB) {
            return true;
        }
        $a = self::staffOf($userA);
        if ($a !== null && $a === self::staffOf($userB)) {
            return true;
        }
        $ka = self::personKeys($userA);

        return $ka !== [] && array_intersect($ka, self::personKeys($userB)) !== [];
    }

    /** R18 第二包补丁：现在的证件 + 以前换下来的证件（对照表 past）；任一相同就是同一个人 @return list<string> */
    public static function personKeys(int $userId): array
    {
        $now = self::personOf($userId);
        $past = $userId > 0 ? ((self::load()['past'] ?? [])[$userId] ?? []) : [];

        return array_values(array_unique(array_merge($now !== null ? [$now] : [], $past)));
    }

    public static function personOf(int $userId): ?string
    {
        $p = $userId > 0 ? ((self::load()['people'] ?? [])[$userId] ?? null) : null;

        return is_string($p) && $p !== '' ? $p : null;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * 能不能审核 / 发起双审单（RT1，规则和说法同 packages/jdy-ops-client 的 SameStaff::pair）：返回 [代码, 给人看的话]，null = 能。
     * $requester = null：正在发起，只查本人。查不到身份、对照表读不到或过期一律拒绝，不退回按账号比。
     *
     * @return array{0: string, 1: string}|null
     */
    public static function refusal(?int $requester, int $user): ?array
    {
        $map = self::load();
        $do = $requester === null ? '不能发起需要审核的操作' : '不能审核';
        if ($map === null) {
            return ['STAFF_MAP_UNAVAILABLE', '员工登记信息读不到或已经过期，暂时'.$do.'，请联系运维检查员工对照表'];
        }
        if (self::staffOf($user) === null) {
            return ['STAFF_NOT_REGISTERED', '该账号没有登记为平台员工，'.$do.'，请联系平台超管在员工管理里登记'];
        }
        if (isset($map['off'][$user])) {
            return ['STAFF_INACTIVE', '该员工已停用、离职或到期，'.$do.'，请先到员工管理里处理'];
        }
        if (self::personOf($user) === null) {
            return ['STAFF_IDENTITY_MISSING', '该员工还没有登记身份证件，'.$do.'。请另一位平台超管在员工管理里核对证件后登记'];
        }
        if ($requester === null) {
            return null;
        }
        if (self::sameStaff($requester, $user)) {
            return ['TWO_PERSON_REQUIRED', '发起人和审核人是同一个人，请另一位平台员工复核'];
        }
        if (self::staffOf($requester) === null) {
            return ['REQUESTER_NOT_REGISTERED', '发起人的账号没有登记为平台员工，这张单不能通过。请先到员工管理里登记发起人，或者驳回后由已登记的员工重新发起'];
        }

        return self::personOf($requester) === null
            ? ['REQUESTER_IDENTITY_MISSING', '发起人还没有登记身份证件，这张单不能通过。请另一位平台超管给发起人登记证件，或者拒绝后由已登记的员工重新提交'] : null;
    }

    /** 读对照表；没有、读不出、格式不对、过期 → null @return array{users: array<int, int>, off: array<int, true>, people: array<int, string>}|null */
    private static function load(): ?array
    {
        try {
            $path = (string) config('jdy2_ops.staff_map', '/opt/jdy2/run/ops/staff-map.json');
            clearstatcache(true, $path);
            $mtime = $path === '' ? false : @filemtime($path);
            if ($mtime === false) {
                return null;
            }
            if (self::$cache === null || self::$cache['path'] !== $path || self::$cache['mtime'] !== $mtime) {
                self::$cache = null;
                $j = json_decode((string) @file_get_contents($path, false, null, 0, 4 * 1024 * 1024), true);
                if (! is_array($j) || ($j['v'] ?? null) !== 1 || ! is_array($j['users'] ?? null)) {
                    return null;
                }
                $users = [];
                foreach ($j['users'] as $u => $s) {
                    if ((is_int($u) || ctype_digit((string) $u)) && is_int($s) && (int) $u > 0 && $s > 0) {
                        $users[(int) $u] = $s;
                    }
                }
                $people = [];
                foreach (is_array($j['people'] ?? null) ? $j['people'] : [] as $u => $pp) {
                    if (isset($users[(int) $u]) && is_string($pp) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $pp) === 1) {
                        $people[(int) $u] = $pp;
                    }
                }
                $past = [];
                foreach (is_array($j['past'] ?? null) ? $j['past'] : [] as $u => $list) {
                    if (isset($users[(int) $u]) && is_array($list)) {
                        $keys = array_values(array_filter($list, static fn ($p) => is_string($p) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $p) === 1));
                        if ($keys !== []) {
                            $past[(int) $u] = array_slice($keys, 0, 50);
                        }
                    }
                }
                $at = is_string($j['at'] ?? null) ? strtotime($j['at']) : $mtime;
                self::$cache = ['path' => $path, 'mtime' => $mtime, 'at' => $at === false ? 0 : min($at, $mtime), 'users' => $users,
                    'off' => array_fill_keys(array_filter((array) ($j['off'] ?? []), 'is_int'), true), 'people' => $people, 'past' => $past];
            }
            $age = time() - self::$cache['at'];

            return $age > self::MAX_AGE || $age < -300 ? null : self::$cache; // 时间在将来（时钟不对）也不能信
        } catch (Throwable) {
            return null;
        }
    }
}
