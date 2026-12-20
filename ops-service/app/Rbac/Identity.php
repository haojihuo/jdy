<?php

namespace App\Rbac;

use App\Support\OpsException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 员工档上的「这是哪个自然人」（R18 / S13-2）。
 * 系统里能可靠认人的只有证件号：手机号、平台微信、公众号绑定在库里都不许重复，同一个人的两个账号必然各是各的，比不出来。
 * 所以由平台超管当面核对证件后登记：库里只存 HMAC 摘要（密钥 OPS_IDENTITY_KEY 只在 ops-service）和末四位提示，不存原号。
 * 对照表 people 里给的是摘要的前 24 位，各服务只拿来比相等。
 */
final class Identity
{
    public const TYPES = ['id_card' => '身份证', 'passport' => '护照', 'hk_mo_tw' => '港澳台通行证', 'other' => '其他证件'];

    /** @return array{digest: string, hint: string, type: string} */
    public static function make(string $type, string $number): array
    {
        if (! isset(self::TYPES[$type])) {
            throw new OpsException('VALIDATION_FAILED', '证件类型不对', 422);
        }
        $key = (string) config('ops.identity_key', '');
        if (strlen($key) < 32) {
            throw new OpsException('IDENTITY_KEY_MISSING', '服务器没有配置证件摘要密钥（OPS_IDENTITY_KEY），请运维重跑 36-ops-service.sh', 503);
        }
        $n = strtoupper((string) preg_replace('/[\s\-]+/u', '', $number));
        if ($type === 'id_card') {
            if (preg_match('/^\d{17}[\dX]$/', $n) !== 1 || ! self::idCardChecksumOk($n)) {
                throw new OpsException('VALIDATION_FAILED', '身份证号不对（18 位，校验位不符）', 422);
            }
        } elseif (preg_match('/^[A-Z0-9]{5,30}$/', $n) !== 1) {
            throw new OpsException('VALIDATION_FAILED', '证件号只能是 5–30 位字母和数字', 422);
        }

        // 身份证和其他证件分开算：同一个人用两种证件登记两次认不出，所以登记页要求优先用身份证
        return ['digest' => hash_hmac('sha256', $type.':'.$n, $key), 'hint' => self::TYPES[$type].' ****'.substr($n, -4), 'type' => $type];
    }

    public static function idCardChecksumOk(string $n): bool
    {
        $w = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $sum += (int) $n[$i] * $w[$i];
        }

        return '10X98765432'[$sum % 11] === $n[17];
    }

    /** 对照表里用的「人」：摘要前 24 位 */
    public static function personKey(?string $digest): ?string
    {
        return $digest === null || $digest === '' ? null : substr($digest, 0, 24);
    }

    public static function digestOf(int $staffId): ?string
    {
        $d = $staffId > 0 ? DB::table('ops_staff')->where('id', $staffId)->value('identity_digest') : null;

        return is_string($d) && $d !== '' ? $d : null;
    }

    /**
     * 同一个证件已经登记在另一位没离职的员工名下，或者是他以前用过、后来换掉的证件 → 拒绝：一个人只能有一个员工身份。
     * R18 第二包补丁：换下来的证件不能转给别的账号（否则新账号能审原账号发起的单子）。离职员工的证件可以给新账号（同一人重新入职）；
     * 对照表的 past 仍把两个账号认作同一个人。
     */
    public static function assertFree(string $digest, int $staffId): void
    {
        $other = DB::table('ops_staff')->where('identity_digest', $digest)->where('id', '<>', $staffId)->where('status', '<>', 'left')->value('id');
        if ($other === null && Schema::hasTable('ops_staff_identity_history')) {
            $other = DB::table('ops_staff_identity_history as h')->join('ops_staff as s', 's.id', '=', 'h.staff_id')->where('h.digest', $digest)
                ->where('h.staff_id', '<>', $staffId)->where('s.status', '<>', 'left')->value('h.staff_id');
            if ($other !== null) {
                throw new OpsException('IDENTITY_TAKEN', '这个证件是员工 #'.$other.' 以前登记过、后来换掉的，不能登记给别的员工。确是登记错了，请联系运维在服务器上处理', 409,
                    ['staff_id' => (int) $other, 'retired' => true]);
            }
        }
        if ($other !== null) {
            throw new OpsException('IDENTITY_TAKEN', '这个证件已经登记在员工 #'.$other.' 名下。同一个人只能有一个员工身份：请先让那位员工离职，或核实是不是登记错了', 409,
                ['staff_id' => (int) $other]);
        }
    }

    /** 这位员工以前用过、已换掉的证件摘要 @return list<string> */
    public static function pastDigests(int $staffId): array
    {
        if ($staffId <= 0 || ! Schema::hasTable('ops_staff_identity_history')) {
            return [];
        }

        return DB::table('ops_staff_identity_history')->where('staff_id', $staffId)->pluck('digest')->map(fn ($d) => (string) $d)->all();
    }

    /** 两位员工是不是同一个人：现在的 + 以前的证件有一个相同 */
    public static function samePerson(int $staffA, int $staffB): bool
    {
        $a = array_filter(array_merge([self::digestOf($staffA)], self::pastDigests($staffA)));
        $b = array_filter(array_merge([self::digestOf($staffB)], self::pastDigests($staffB)));

        return $a !== [] && array_intersect($a, $b) !== [];
    }

    /** 换证件时把旧的记进历史（同一事务里调用） */
    public static function retire(int $staffId, ?string $digest, ?string $hint, int $changeId): void
    {
        if ($digest === null || $digest === '' || ! Schema::hasTable('ops_staff_identity_history')) {
            return;
        }
        DB::table('ops_staff_identity_history')->insertOrIgnore(['staff_id' => $staffId, 'digest' => $digest, 'hint' => $hint, 'change_id' => $changeId,
            'source' => 'change', 'retired_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array{registered: bool, hint: ?string, set_at: ?string, via: ?string} */
    public static function present(object $s): array
    {
        return ['registered' => ($s->identity_digest ?? null) !== null && $s->identity_digest !== '', 'hint' => $s->identity_hint ?? null,
            'set_at' => Directory::iso($s->identity_set_at ?? null), 'via' => $s->identity_via ?? null];
    }
}
