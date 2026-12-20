<?php

namespace Jdy2\TenantKit\Security;

use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * G3 个人信息模式扫描（M3 §3.4）：默认值、选项、打印静态文字、提示词、示例数据里的手机号、身份证、银行卡、邮箱、详细地址。
 * 只报 warning，由人审确认（模板里写「示例：13800000000」这种占位是常见的合法用法）。
 * 身份证校验第 18 位校验码、银行卡过 Luhn，降低把流水号、订单号误报成证件号的概率。
 */
final class PiiScanner
{
    /** @return list<array{level: string, code: string, object: string, path: string, value: string, what: string}> */
    public function scan(PortablePackage $pkg): array
    {
        $out = [];
        foreach ($pkg->objects as $key => $o) {
            foreach ($this->scanData($o['data']) as $h) {
                $out[] = ['level' => 'warning', 'code' => 'PII_'.strtoupper($h['kind']), 'object' => $key, 'path' => $h['path'], 'value' => self::mask($h['value']), 'what' => $h['what']];
            }
        }

        return $out;
    }

    /** @return list<array{kind: string, path: string, value: string, what: string}> */
    public function scanData(mixed $data, string $path = '$'): array
    {
        $out = [];
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                $out = array_merge($out, $this->scanData($v, $path.'.'.$k));
            }

            return $out;
        }
        if (! is_string($data) && ! is_int($data)) {
            return [];
        }
        $s = (string) $data;
        if ($s === '' || str_starts_with($s, 'data:') || str_contains($s, '@@asset:')) {
            return [];
        }
        $ids = [];
        if (preg_match_all('/(?<![0-9A-Za-z])(\d{17}[\dXx])(?![0-9A-Za-z])/', $s, $m)) {
            foreach ($m[1] as $v) {
                if (self::idCardOk($v)) {
                    $out[] = ['kind' => 'id_card', 'path' => $path, 'value' => $v, 'what' => '身份证号'];
                    $ids[$v] = true;
                }
            }
        }
        if (preg_match_all('/(?<![0-9])(\d{16,19})(?![0-9])/', $s, $m)) {
            foreach ($m[1] as $v) {
                if (! isset($ids[$v]) && self::luhn($v) && ! preg_match('/^(\d)\1+$/', $v)) {
                    $out[] = ['kind' => 'bank_card', 'path' => $path, 'value' => $v, 'what' => '银行卡号'];
                }
            }
        }
        if (preg_match_all('/(?<![0-9])(1[3-9]\d{9})(?![0-9])/', $s, $m)) {
            foreach ($m[1] as $v) {
                $out[] = ['kind' => 'phone', 'path' => $path, 'value' => $v, 'what' => '手机号'];
            }
        }
        if (preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $s, $m)) {
            foreach ($m[0] as $v) {
                $out[] = ['kind' => 'email', 'path' => $path, 'value' => $v, 'what' => '邮箱'];
            }
        }
        if (preg_match('/[\x{4e00}-\x{9fa5}]{2,}(省|市|自治区)[\x{4e00}-\x{9fa5}]{0,8}(市|区|县|州)[\x{4e00}-\x{9fa5}0-9]{1,20}(路|街|道|巷|弄|村|镇)[\x{4e00}-\x{9fa5}0-9\-]{0,10}(号|栋|楼|室|单元)/u', $s, $m)) {
            $out[] = ['kind' => 'address', 'path' => $path, 'value' => $m[0], 'what' => '详细地址'];
        }

        return $out;
    }

    public static function idCardOk(string $v): bool
    {
        $w = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
        $c = ['1', '0', 'X', '9', '8', '7', '6', '5', '4', '3', '2'];
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $sum += (int) $v[$i] * $w[$i];
        }
        $month = (int) substr($v, 10, 2);
        $day = (int) substr($v, 12, 2);

        return strtoupper($v[17]) === $c[$sum % 11] && $month >= 1 && $month <= 12 && $day >= 1 && $day <= 31;
    }

    public static function luhn(string $v): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($v) - 1; $i >= 0; $i--) {
            $n = (int) $v[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = ! $alt;
        }

        return $sum % 10 === 0;
    }

    private static function mask(string $v): string
    {
        $n = mb_strlen($v);

        return $n <= 4 ? str_repeat('*', $n) : mb_substr($v, 0, 3).str_repeat('*', max(1, $n - 5)).mb_substr($v, -2);
    }
}
