<?php

namespace App\Modules\Coop\Support;

/** 脱敏工具（P3 §3.3 线索可见字段、R7 个人信息） */
final class Mask
{
    /** 企业名：「天津某某科技有限公司」→「天津**科技有限公司」（保留前 2 个字和后缀，至少遮 2 个字） */
    public static function companyName(?string $name): string
    {
        $name = trim((string) $name);
        $len = mb_strlen($name);
        if ($len === 0) {
            return '某企业';
        }
        if ($len <= 4) {
            return mb_substr($name, 0, 1).'**';
        }
        $suffix = min(6, $len - 4);

        return mb_substr($name, 0, 2).'**'.mb_substr($name, $len - $suffix);
    }

    public static function mobile(?string $m): ?string
    {
        if ($m === null || $m === '') {
            return null;
        }
        $d = preg_replace('/\D/', '', $m);

        return strlen($d) >= 7 ? substr($d, 0, 3).'****'.substr($d, -4) : '****';
    }

    public static function email(?string $e): ?string
    {
        if (! $e || ! str_contains($e, '@')) {
            return null;
        }
        [$u, $d] = explode('@', $e, 2);

        return mb_substr($u, 0, 1).'***@'.$d;
    }

    /** 证书编号：只露前 2 后 2 */
    public static function certNo(?string $no): ?string
    {
        if (! $no) {
            return null;
        }
        $len = mb_strlen($no);

        return $len <= 4 ? str_repeat('*', $len) : mb_substr($no, 0, 2).str_repeat('*', max(2, $len - 4)).mb_substr($no, -2);
    }

    /** 地址只到市：取「省 / 市」前缀（companies.address 是自由文本，尽力截取） */
    public static function city(?string $address): ?string
    {
        if (! $address) {
            return null;
        }
        if (preg_match('/^(.{2,8}?(?:省|自治区))?(.{2,8}?(?:市|自治州|地区|盟))/u', $address, $m)) {
            return ($m[1] ?? '').$m[2];
        }

        return mb_substr($address, 0, 6);
    }

    /** 注册时长区间 */
    public static function ageBand(?string $registeredAt): ?string
    {
        if (! $registeredAt) {
            return null;
        }
        $days = (int) floor((time() - strtotime($registeredAt)) / 86400);

        return match (true) {
            $days < 30 => '1 个月内',
            $days < 180 => '1–6 个月',
            $days < 365 => '6–12 个月',
            $days < 1095 => '1–3 年',
            default => '3 年以上',
        };
    }
}
