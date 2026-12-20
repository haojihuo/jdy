<?php

namespace App\Modules\Coop\Support;

use Illuminate\Support\Facades\DB;

/**
 * 联系方式与敏感词识别（P3 §2.5）。一期纯规则：内置联系方式正则 + 平台维护的 pd_sensitive_words。
 *  - 主页 / 案例 / 品牌名：命中即拦截保存（scan 返回命中，调用方抛 422 并标出位置）
 *  - 合作前会话：命中的联系方式打码为「[联系方式已隐藏]」，消息照发（mask）
 */
final class Sensitive
{
    public const MASK = '[联系方式已隐藏]';

    /** 内置联系方式规则：kind => 正则（u 修饰，不区分大小写） */
    private const CONTACT_RULES = [
        // 手机号（允许中间空格 / 横线分隔，防「138 1234 5678」）
        'mobile' => '/(?<!\d)1[3-9]\d(?:[\s\-]?\d){8}(?!\d)/u',
        'landline' => '/(?<!\d)0\d{2,3}[\s\-]?\d{7,8}(?!\d)/u',
        'email' => '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u',
        'url' => '/(?:https?:\/\/|www\.)[^\s，。]+|[A-Za-z0-9\-]+\.(?:com|cn|net|org|top|vip|xyz|cc|io)(?:\/[^\s，。]*)?/iu',
        // 微信号与常见变体（v 信 / vx / 薇信 / 加我 …）后面跟账号
        'wechat' => '/(?:微信|weixin|wechat|v信|V信|vx|wx|薇信|威信|徽信|加我|加v|加V)\s*(?:号|账号)?\s*[:：]?\s*[A-Za-z][A-Za-z0-9_\-]{4,19}/iu',
        'qq' => '/(?:qq|扣扣|企鹅|q号)\s*(?:号)?\s*[:：]?\s*\d{5,11}/iu',
    ];

    /**
     * @return list<array{kind:string, match:string, offset:int, action:string}>
     */
    public static function scan(string $text, string $scope = 'all'): array
    {
        if ($text === '') {
            return [];
        }
        $hits = [];
        foreach (self::CONTACT_RULES as $kind => $re) {
            if (preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$s, $off]) {
                    $hits[] = ['kind' => $kind, 'match' => $s, 'offset' => mb_strlen(substr($text, 0, $off)), 'action' => 'mask'];
                }
            }
        }
        foreach (self::words($scope) as $w) {
            $re = $w->kind === 'regex' ? '/'.str_replace('/', '\/', $w->pattern).'/iu' : '/'.preg_quote($w->pattern, '/').'/iu';
            if (@preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$s, $off]) {
                    $hits[] = ['kind' => 'word', 'match' => $s, 'offset' => mb_strlen(substr($text, 0, $off)), 'action' => $w->action];
                }
            }
        }

        return $hits;
    }

    public static function hasContact(string $text): bool
    {
        foreach (self::scan($text) as $h) {
            if ($h['kind'] !== 'word') {
                return true;
            }
        }

        return false;
    }

    /** 把联系方式（及 action=mask 的敏感词）替换成占位；返回 [打码后文本, 是否打过码] */
    public static function mask(string $text, string $scope = 'message'): array
    {
        $masked = false;
        foreach (self::CONTACT_RULES as $re) {
            $text = preg_replace_callback($re, function () use (&$masked) {
                $masked = true;

                return self::MASK;
            }, $text);
        }
        foreach (self::words($scope) as $w) {
            if ($w->action !== 'mask') {
                continue;
            }
            $re = $w->kind === 'regex' ? '/'.str_replace('/', '\/', $w->pattern).'/iu' : '/'.preg_quote($w->pattern, '/').'/iu';
            $new = @preg_replace($re, '***', $text);
            if (is_string($new) && $new !== $text) {
                $text = $new;
                $masked = true;
            }
        }

        return [$text, $masked];
    }

    /**
     * 主页类保存校验：多个字段一起查，命中就抛 422，errors 按字段列出命中内容与位置。
     *
     * @param array<string, string> $fields
     */
    public static function assertClean(array $fields): void
    {
        $errors = [];
        foreach ($fields as $field => $text) {
            foreach (self::scan((string) $text, 'profile') as $h) {
                if ($h['kind'] === 'word' && $h['action'] !== 'block') {
                    continue;
                }
                $errors[$field][] = sprintf('第 %d 个字附近含%s「%s」，主页不允许出现联系方式或违禁词', $h['offset'] + 1, self::label($h['kind']), $h['match']);
            }
        }
        if ($errors) {
            throw CoopException::invalid($errors, '内容含联系方式或违禁词，请修改后再保存');
        }
    }

    public static function label(string $kind): string
    {
        return ['mobile' => '手机号', 'landline' => '座机号', 'email' => '邮箱', 'url' => '网址', 'wechat' => '微信号', 'qq' => 'QQ 号', 'word' => '违禁词'][$kind] ?? $kind;
    }

    private static function words(string $scope)
    {
        static $cache = [];
        $key = $scope;
        if (! isset($cache[$key]) || app()->runningUnitTests()) {
            $cache[$key] = DB::table('pd_sensitive_words')->where('enabled', 1)
                ->whereIn('scope', $scope === 'all' ? ['profile', 'message', 'all'] : [$scope, 'all'])->get();
        }

        return $cache[$key];
    }
}
