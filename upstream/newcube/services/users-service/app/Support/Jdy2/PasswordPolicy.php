<?php

namespace App\Support\Jdy2;

/**
 * jdy2 overlay 新增文件（FD8 修复 F2 / E01 P2-1、E10 P1-5）：新密码的强度规则（后端，前端 utils/jdy2-password-policy.ts 同一套）。
 *
 * 上游改密 / 重置只校验格式 ^\w{6,18}$，强制改密页填 123456 也能「修改成功」——而改密页自己的安全提示就写着不要用 123456；
 * 代开账号的初始密码（ProvisionPassword）也把 123456 视为弱口令拒绝，两边口径不一致。
 *
 * 规则（格式仍是上游的 6–18 位字母 / 数字 / 下划线，这里只多拒绝弱口令）：
 *  1. 必须同时包含字母和数字；
 *  2. 不能是同一个字符重复（111111、aaaaaa）；
 *  3. 不能是连续递增 / 递减的数字或字母（123456、654321、abcdef）；
 *  4. 不能是常见弱口令（password、qwerty、abc123、a123456、123456a…，大小写不敏感）。
 */
final class PasswordPolicy
{
    public const HINT = '密码需 6–18 位，只能是字母、数字、下划线，且必须同时包含字母和数字；不能用 123456、abc123、password 这类常见密码';

    /** 小写比较 */
    private const COMMON = [
        'password', 'passw0rd', 'password1', 'password123', 'qwerty', 'qwerty123', 'qwe123', 'qwer1234', 'asdf1234', 'asd123',
        'abc123', 'abc1234', 'abc12345', 'abcd1234', 'a123456', 'a1234567', 'a12345678', 'aa123456', 'a1b2c3', 'a1b2c3d4',
        '123456a', '123456abc', '1234abcd', '123abc', '1q2w3e', '1q2w3e4r', '1qaz2wsx', 'zxcvbnm123', 'iloveyou1',
        'admin123', 'admin888', 'root123', 'test123', 'woaini1314', 'aaa111', 'abc123456', 'qq123456', 'a11111', 'a111111',
    ];

    /** 返回 null = 合格；否则是给用户看的原因 */
    public static function check(mixed $password): ?string
    {
        if (! is_string($password) || preg_match('/^\w{6,18}$/', $password) !== 1) {
            return '密码需 6–18 位，只能是字母、数字、下划线';
        }
        if (preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            return '密码必须同时包含字母和数字';
        }
        $lower = strtolower($password);
        if (in_array($lower, self::COMMON, true) || self::isRepeat($lower) || self::isSequence($lower)) {
            return '密码太简单（如 123456、abc123、password 这类常见密码），请换一个';
        }

        return null;
    }

    private static function isRepeat(string $s): bool
    {
        return preg_match('/^(.)\1+$/', $s) === 1;
    }

    /** 整串是步长 ±1 的连续字符（同为数字或同为字母） */
    private static function isSequence(string $s): bool
    {
        $len = strlen($s);
        if ($len < 3) {
            return false;
        }
        foreach ([1, -1] as $step) {
            $ok = true;
            for ($i = 1; $i < $len; $i++) {
                $a = $s[$i - 1];
                $b = $s[$i];
                if (ctype_digit($a) !== ctype_digit($b) || ord($b) - ord($a) !== $step) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /** 生成一次性临时密码：10 位，去掉易混字符，保证字母 + 数字都有，且本身通过 check() */
    public static function temporary(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $all = $letters.$digits;
        do {
            $chars = [$letters[random_int(0, strlen($letters) - 1)], $digits[random_int(0, strlen($digits) - 1)]];
            for ($i = 2; $i < 10; $i++) {
                $chars[] = $all[random_int(0, strlen($all) - 1)];
            }
            for ($i = count($chars) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
            }
            $pwd = implode('', $chars);
        } while (self::check($pwd) !== null);

        return $pwd;
    }
}
