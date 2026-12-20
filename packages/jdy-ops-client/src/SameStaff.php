<?php

namespace Jdy2\OpsClient;

use Throwable;

/**
 * 「不能自审」按员工判断（契约 product/24 F2；用法见 product/admin-handoff/Y1-权限点.md §6）。
 *
 * 放行审核只能用这两个（RT1：查不到身份一律拒绝，不退回按账号比）：
 *   SameStaff::problem(int $user): ?string            一个人能不能发起 / 审核：null = 能
 *   SameStaff::pair(int $requester, int $reviewer)    两个人能不能构成双审：null = 能；发起人是客户 / 服务商 / 系统时第三个参数传 true
 *   SameStaff::message(string $problem): string       给人看的话
 *
 *   SameStaff::same(int $userA, int $userB): bool
 *     只回答「认不认得出是同一人」：user_id 相同、映射里是同一个 staff_id、或登记的证件摘要相同（同一个自然人登记成了两位员工）。false 不代表是两个人，只能用在「撤回」「是不是我的单子」「驳回」。
 *     0 / 负数与任何人都不算同一人。
 *   SameStaff::staffOf(int $userId): ?int
 *   SameStaff::sameStaffIds(?int $a, ?int $b): bool   已拿到网关 X-Ops-Staff-Id 时直接比
 *
 * 映射：ops-service 每台机器每分钟写一次的 JSON 文件
 *   {"v":1,"at":"…","users":{"<user_id>":<staff_id>},"off":[已停用 / 离职 / 到期的 user_id],"people":{"<user_id>":"<证件摘要>"}}
 * people 是另一位平台超管核对证件后登记的「这是哪个自然人」（ops 侧 HMAC 摘要截断，不可逆）。没有的员工不能发起或审核双审单。
 * past（R18 第二包补丁）："past":{"<user_id>":["<换下来的证件摘要>",…]}：这个账号以前登记过、后来换掉的证件。
 *   两个账号只要「现在的 + 以前的」证件有一个相同，就当作同一个人——旧证件转登记给别的账号，也审不了原账号发起的单子。
 * 超过 MAX_AGE 没更新算过期，当作没有。路径按顺序取
 *   useMapFile() 设的 → 环境变量 JDY2_OPS_STAFF_MAP → /opt/jdy2/run/ops/staff-map.json。
 * 同一进程里按文件 mtime 缓存（最多 10 秒复查一次）。不依赖 Laravel、不发网络请求、永不抛异常。
 */
final class SameStaff
{
    public const DEFAULT_PATH = '/opt/jdy2/run/ops/staff-map.json';

    /** 映射多久没更新算过期（秒）。每分钟写一次，30 分钟 = 连续漏写 30 次，肯定是定时任务或 ops 库出了问题 */
    public const MAX_AGE = 1800;

    public const SAME = 'SAME_PERSON';

    public const NOT_STAFF = 'STAFF_NOT_REGISTERED';

    public const REQUESTER_NOT_STAFF = 'REQUESTER_NOT_REGISTERED';

    public const STAFF_OFF = 'STAFF_INACTIVE';

    public const NO_IDENTITY = 'STAFF_IDENTITY_MISSING';

    public const REQUESTER_NO_IDENTITY = 'REQUESTER_IDENTITY_MISSING';

    public const UNAVAILABLE = 'STAFF_MAP_UNAVAILABLE';

    private const MESSAGES = [
        self::SAME => '发起人和审核人不能是同一个人',
        self::NOT_STAFF => '该账号没有登记为平台员工，不能审核，请联系平台超管在员工管理里登记',
        self::REQUESTER_NOT_STAFF => '发起人的账号没有登记为平台员工，这张单不能通过。请先到员工管理里登记发起人，或者驳回后由已登记的员工重新发起',
        self::STAFF_OFF => '该员工已停用、离职或到期，不能审核，请先到员工管理里处理',
        self::NO_IDENTITY => '该员工还没有登记身份证件，不能审核。请另一位平台超管在员工管理里核对证件后登记',
        self::REQUESTER_NO_IDENTITY => '发起人还没有登记身份证件，这张单不能通过。请另一位平台超管给发起人登记证件，或者驳回后由已登记的员工重新发起',
        self::UNAVAILABLE => '员工登记信息读不到或已经过期，暂时不能审核，请联系运维检查员工对照表',
    ];

    /** @var array<int, int>|null 测试注入 */
    private static ?array $injected = null;

    /** @var list<int> 测试注入：已停用的账号 */
    private static array $injectedOff = [];

    /** @var array<int, string> 测试注入：账号 => 证件摘要 */
    private static array $injectedPeople = [];

    /** @var array<int, list<string>> */
    private static array $injectedPast = [];

    private static ?string $path = null;

    /** @var array{path: string, mtime: int, checked: int, at: int, users: array<int, int>, off: array<int, true>, people: array<int, string>}|null */
    private static ?array $cache = null;

    /** 这个人能不能发起 / 审核双审单：null = 能，否则是上面的代码之一 */
    public static function problem(int $userId): ?string
    {
        if (! self::available()) {
            return self::UNAVAILABLE;
        }
        if (self::staffOf($userId) === null) {
            return self::NOT_STAFF;
        }

        if (isset(self::off()[$userId])) {
            return self::STAFF_OFF;
        }

        return self::personOf($userId) === null ? self::NO_IDENTITY : null;
    }

    /**
     * 发起人和审核人能不能构成双审：null = 能。
     * $outside = true：发起人本来就不是平台员工（客户、服务商、系统任务），只查审核人；认得出是同一人时仍然拒绝。
     * 发起人后来停用 / 离职不影响他以前发起的单子。
     */
    public static function pair(int $requester, int $reviewer, bool $outside = false): ?string
    {
        if (self::same($requester, $reviewer)) {
            return self::SAME;
        }
        if (($p = self::problem($reviewer)) !== null) {
            return $p;
        }

        if ($outside) {
            return null;
        }
        if (self::staffOf($requester) === null) {
            return self::REQUESTER_NOT_STAFF;
        }

        return self::personOf($requester) === null ? self::REQUESTER_NO_IDENTITY : null;
    }

    public static function message(string $problem, bool $requesting = false): string
    {
        $m = self::MESSAGES[$problem] ?? self::MESSAGES[self::UNAVAILABLE];

        return $requesting ? str_replace('不能审核', '不能发起需要审核的操作', $m) : $m;
    }

    /** 映射读得到、格式对、没过期 */
    public static function available(): bool
    {
        return self::$injected !== null || self::load() !== null;
    }

    public static function same(int $userA, int $userB): bool
    {
        if ($userA <= 0 || $userB <= 0) {
            return false;
        }
        if ($userA === $userB) {
            return true;
        }
        $a = self::staffOf($userA);
        $b = self::staffOf($userB);
        if ($a !== null && $a === $b) {
            return true;
        }
        $ka = self::personKeys($userA);

        return $ka !== [] && array_intersect($ka, self::personKeys($userB)) !== [];
    }

    /** 这个账号现在和以前登记过的证件摘要（R18 第二包补丁）@return list<string> */
    public static function personKeys(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $past = (self::$injected !== null ? self::$injectedPast : (self::load()['past'] ?? []))[$userId] ?? [];
        $now = self::personOf($userId);

        return array_values(array_unique(array_merge($now !== null ? [$now] : [], $past)));
    }

    /** 登记过的证件摘要；没登记、不是员工 → null */
    public static function personOf(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        $p = (self::$injected !== null ? self::$injectedPeople : (self::load()['people'] ?? []))[$userId] ?? null;

        return is_string($p) && $p !== '' ? $p : null;
    }

    public static function sameStaffIds(?int $a, ?int $b): bool
    {
        return $a !== null && $b !== null && $a > 0 && $a === $b;
    }

    public static function staffOf(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }
        $sid = (self::$injected ?? self::load()['users'] ?? [])[$userId] ?? null;

        return is_int($sid) && $sid > 0 ? $sid : null;
    }

    /**
     * 测试用：直接给映射（user_id => staff_id）；null = 恢复读文件。
     * $people = null：每位员工按自己的员工号当作一个已登记证件的人；要测证件时显式给 user_id => 摘要。
     *
     * @param  array<int|string, int>|null  $map  @param list<int> $off  @param array<int|string, string>|null $people
     */
    public static function useMap(?array $map, array $off = [], ?array $people = null, array $past = []): void
    {
        self::$injectedOff = $off;
        self::$injectedPast = self::normalizePast($past);
        self::$injected = $map === null ? null : self::normalize($map);
        self::$injectedPeople = $people !== null ? self::normalizePeople($people)
            : array_map(static fn (int $s): string => 'staff-'.$s, self::$injected ?? []);
        self::$cache = null;
    }

    /** 改映射文件路径（null = 恢复缺省） */
    public static function useMapFile(?string $path): void
    {
        self::$path = $path;
        self::$injected = null;
        self::$cache = null;
    }

    /** @return array<int, true> */
    private static function off(): array
    {
        return self::$injected !== null ? array_fill_keys(self::$injectedOff, true) : (self::load()['off'] ?? []);
    }

    /** 读映射文件；没有、读不出、格式不对、过期 → null @return array{users: array<int, int>, off: array<int, true>, people: array<int, string>}|null */
    private static function load(): ?array
    {
        try {
            $path = self::$path ?? ((string) (getenv('JDY2_OPS_STAFF_MAP') ?: '') ?: self::DEFAULT_PATH);
            $now = time();
            $c = self::$cache;
            if ($c === null || $c['path'] !== $path || $now - $c['checked'] >= 10) {
                clearstatcache(true, $path);
                $mtime = @filemtime($path);
                if ($mtime === false) {
                    self::$cache = null;

                    return null;
                }
                if ($c !== null && $c['path'] === $path && $c['mtime'] === $mtime) {
                    $c['checked'] = $now;
                } else {
                    $raw = @file_get_contents($path, false, null, 0, 4 * 1024 * 1024);
                    $j = is_string($raw) ? json_decode($raw, true) : null;
                    if (! is_array($j) || ($j['v'] ?? null) !== 1 || ! is_array($j['users'] ?? null)) {
                        self::$cache = null;

                        return null;
                    }
                    // 写入时间以文件里的 at 为准，和修改时间取早的：从别处拷来的旧文件修改时间是新的
                    $at = is_string($j['at'] ?? null) ? strtotime($j['at']) : $mtime;
                    $off = array_filter((array) ($j['off'] ?? []), 'is_int');
                    $users = self::normalize($j['users']);
                    $c = ['path' => $path, 'mtime' => $mtime, 'checked' => $now, 'at' => $at === false ? 0 : min($at, $mtime),
                        'users' => $users, 'off' => array_fill_keys($off, true),
                        'people' => array_intersect_key(self::normalizePeople(is_array($j['people'] ?? null) ? $j['people'] : []), $users),
                        'past' => array_intersect_key(self::normalizePast(is_array($j['past'] ?? null) ? $j['past'] : []), $users)];
                }
                self::$cache = $c;
            }

            // 时间在将来（时钟不对）也不能信
            return $now - $c['at'] > self::MAX_AGE || $c['at'] - $now > 300 ? null : $c;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<int|string, mixed> $m @return array<int, string> */
    private static function normalizePeople(array $m): array
    {
        $out = [];
        foreach ($m as $u => $p) {
            if ((is_int($u) || (is_string($u) && ctype_digit($u))) && (int) $u > 0 && is_string($p) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $p) === 1) {
                $out[(int) $u] = $p;
            }
        }

        return $out;
    }

    /** @param array<int|string, mixed> $m @return array<int, list<string>> */
    private static function normalizePast(array $m): array
    {
        $out = [];
        foreach ($m as $u => $list) {
            if ((is_int($u) || (is_string($u) && ctype_digit($u))) && (int) $u > 0 && is_array($list)) {
                $keys = array_values(array_filter($list, static fn ($p) => is_string($p) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $p) === 1));
                if ($keys !== []) {
                    $out[(int) $u] = array_slice($keys, 0, 50);
                }
            }
        }

        return $out;
    }

    /** @param array<int|string, mixed> $m @return array<int, int> */
    private static function normalize(array $m): array
    {
        $out = [];
        foreach ($m as $u => $s) {
            if ((is_int($u) || (is_string($u) && ctype_digit($u))) && is_int($s) && (int) $u > 0 && $s > 0) {
                $out[(int) $u] = $s;
            }
        }

        return $out;
    }
}
