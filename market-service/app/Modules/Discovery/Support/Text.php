<?php

namespace App\Modules\Discovery\Support;

/**
 * 搜索词归一与评价 / 问答机审（M1 §5.7）。
 * 归一：小写、去全半角空白与标点，让「隐患 等级」「隐患等级」落到同一个词条（字段词表、零结果统计、同义词都用它）。
 * 机审只做规则：联系方式（手机号 / 微信 / QQ / 邮箱 / 网址）与敏感词命中 → 转人审，不直接拒；不给前端可绕过的提示细节。
 */
final class Text
{
    private const SENSITIVE = ['加微信', '加v', '私下交易', '返现', '刷单', '好评返', '代开发票', '赌博', '色情'];

    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = (string) preg_replace('/[\s\x{3000}\p{P}\p{S}]+/u', '', $s);

        return mb_substr($s, 0, 64);
    }

    /** LIKE 参数转义（%、_ 是通配符） */
    public static function like(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $s);
    }

    /** MySQL BOOLEAN MODE 查询串：去掉操作符，ngram 下按整串短语查 */
    public static function boolean(string $s): string
    {
        $s = trim((string) preg_replace('/[+\-<>()~*"@]+/u', ' ', $s));

        return $s === '' ? '' : '"'.$s.'"';
    }

    /** @return list<string> 命中的机审原因；空 = 通过 */
    public static function moderate(?string $text): array
    {
        $t = (string) $text;
        if ($t === '') {
            return [];
        }
        $hits = [];
        if (preg_match('/1[3-9]\d{9}/', (string) preg_replace('/[\s\-]/', '', $t))) {
            $hits[] = 'CONTACT_PHONE';
        }
        if (preg_match('/(微信|vx|wx|qq)\s*[:：号]?\s*[a-z0-9_\-]{5,}/iu', $t)) {
            $hits[] = 'CONTACT_IM';
        }
        if (preg_match('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $t) || preg_match('#https?://|www\.#i', $t)) {
            $hits[] = 'CONTACT_LINK';
        }
        $lt = mb_strtolower($t);
        foreach (self::SENSITIVE as $w) {
            if (mb_strpos($lt, $w) !== false) {
                $hits[] = 'SENSITIVE';
                break;
            }
        }

        return $hits;
    }
}
