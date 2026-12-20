<?php

namespace App\Modules\Core\Services;

/**
 * 通知没带业务编号（ref）时按内容补一个：同一内容 10 分钟内仍合成一条，内容不同（另一家企业、另一张单、另一个原因）各发各的。
 * 起因：Notifier 按「同一人 + 同一事件 + ref」合并且只留第一条的文案，合作、聊天、伙伴申请类都没带 ref，同一分钟里的第二条就丢了。
 */
final class NotifyRef
{
    /**
     * @param  array<string, mixed>  $vars
     * @return array<string, mixed>
     */
    public static function fill(array $vars): array
    {
        if ((string) ($vars['ref'] ?? '') === '') {
            unset($vars['ref']);
            $flat = $vars;
            ksort($flat);
            $vars['ref'] = 'c:'.substr(sha1((string) json_encode($flat, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)), 0, 24);
        }

        return $vars;
    }
}
