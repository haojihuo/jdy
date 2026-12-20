<?php

namespace App\Modules\Delegation\Support;

/**
 * 审核意见的统一形状（X2 修 R3 P1-10 / P1-12）。
 *
 * 为什么要统一：差异审核页发 {comment: 总体意见, comments: {差异节点键: 意见}}，早期的数据维护审核只发 {comments: "一句话"}，
 * 控制器原来只读 comments，只填总体意见的驳回会被当成「没写意见」拒掉，通过时总体意见也丢了；伙伴侧又要按同一形状展示。
 *
 * 入参两种都收：comment（字符串）+ comments（字符串 = 总体意见；对象 = 逐对象意见；列表 [{key,text}] 也认）。
 * 落库：{"comment": "...", "items": {"key": "..."}}；读出时兼容旧数据（纯字符串、纯对象）。
 */
final class ReviewComments
{
    private const MAX_ITEMS = 200;

    private const MAX_LEN = 2000;

    /**
     * @return array{comment: string, items: array<string, string>}
     */
    public static function normalize(mixed $comment, mixed $comments): array
    {
        $overall = is_scalar($comment) ? self::text($comment) : '';
        $items = [];
        if (is_string($comments)) {
            if ($overall === '') {
                $overall = self::text($comments);
            }
        } elseif (is_array($comments)) {
            $items = self::items($comments);
        }

        return ['comment' => $overall, 'items' => $items];
    }

    /**
     * 读库里的 comments_json（可能是旧形状）。
     *
     * @return array{comment: string, items: array<string, string>}
     */
    public static function split(mixed $stored): array
    {
        if (is_string($stored)) {
            return ['comment' => self::text($stored), 'items' => []];
        }
        if (! is_array($stored)) {
            return ['comment' => '', 'items' => []];
        }
        if (array_key_exists('comment', $stored) || array_key_exists('items', $stored)) {
            return [
                'comment' => is_scalar($stored['comment'] ?? null) ? self::text($stored['comment']) : '',
                'items' => is_array($stored['items'] ?? null) ? self::items($stored['items']) : [],
            ];
        }

        return ['comment' => '', 'items' => self::items($stored)];
    }

    /** @return array<string, string> */
    private static function items(array $raw): array
    {
        $out = [];
        foreach ($raw as $k => $v) {
            if (count($out) >= self::MAX_ITEMS) {
                break;
            }
            if (is_array($v)) {
                // 列表形状 [{key, text}] / [{ref, msg}]
                $key = (string) ($v['key'] ?? $v['ref'] ?? '');
                $txt = $v['text'] ?? $v['comment'] ?? $v['msg'] ?? null;
            } else {
                $key = is_string($k) ? $k : '';
                $txt = $v;
            }
            $key = mb_substr(trim($key), 0, 120);
            $txt = is_scalar($txt) ? self::text($txt) : '';
            if ($key !== '' && $txt !== '') {
                $out[$key] = $txt;
            }
        }

        return $out;
    }

    private static function text(mixed $v): string
    {
        return mb_substr(trim((string) $v), 0, self::MAX_LEN);
    }
}
