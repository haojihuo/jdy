<?php

namespace App\Market\Support;

/**
 * 给客户看的报错：把程序原文（cURL、数据库、内部地址）换成大白话。原文只进服务日志。
 * 只换技术原文那一段，我们自己写的话原样留着；查得出是哪个服务的，说清是哪个。
 */
final class PlainError
{
    private const SERVICES = ['/forms' => '表单服务', '/approval' => '审批服务', '/workflow' => '审批服务', '/print' => '打印服务', '/oss' => '文件服务', '/system-apps' => '系统服务', '/rules' => '规则服务', '/data' => '数据服务'];

    public static function say(string $s): string
    {
        $s = (string) preg_replace_callback('~(?:服务不可达：|[\w-]+ (?:连不上|不可达)：)?cURL error \d+(?:(?! for https?://)[^\n])*(?: for (https?://[^\s。；，"」）]+))?~u',
            static fn (array $m): string => '连不上'.self::service($m[1] ?? '').'，请稍后再试', $s);
        $s = (string) preg_replace('~(?:连不上租户库 \S+?：)?SQLSTATE\[[^\n]*~u', '数据没有存成，请稍后再试', $s);
        $s = (string) preg_replace('~(?<![\w])Server Error(?![\w])~u', '服务临时出错，请稍后再试', $s);
        $s = (string) preg_replace('~(?:App|Jdy2|Illuminate|GuzzleHttp)\\\\[^\n]*|Undefined (?:array key|property|variable)[^\n]*~u', '程序出错，平台会处理', $s);
        $s = (string) preg_replace('~worker 中途退出|WORKER_INTERRUPTED~u', '中途被打断', $s);

        return (string) preg_replace('~https?://(?:localhost|127\.|10\.|192\.168\.|172\.(?:1[6-9]|2\d|3[01])\.)[^\s。；，"」）]*~u', '（内部地址）', $s);
    }

    /** 整份结果逐个字符串过一遍 */
    public static function deep(mixed $v): mixed
    {
        return is_string($v) ? self::say($v) : (is_array($v) ? array_map(self::deep(...), $v) : $v);
    }

    private static function service(string $url): string
    {
        foreach (self::SERVICES as $k => $n) {
            if (str_contains($url, $k)) {
                return $n;
            }
        }

        return '系统的一个服务';
    }
}
