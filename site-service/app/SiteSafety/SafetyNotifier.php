<?php

namespace App\SiteSafety;

use App\Site\Models\Site;
use App\Support\Jdy2Notify;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 新增文件（G7 2026-12-19，缺口第 10 项「不发通知」）：官网内容安全审核（平台审核）的结果通知企业。
 * 通知网站负责人（站点 owner）和企业管理员；每张审核单每种结果只发一次；发不出去只记日志，不影响审核。
 */
final class SafetyNotifier
{
    public static function reviewed(Site $site, int $reviewId, bool $approved, string $reason = ''): void
    {
        try {
            $cid = (int) $site->company_id;
            $owner = (int) ($site->owner_user_id ?? 0);
            $s = is_array($site->settings) ? $site->settings : [];
            $name = trim((string) ($s['brand']['name'] ?? $s['info']['company'] ?? ''));
            $name = $name !== '' ? mb_substr($name, 0, 30) : (string) $site->slug;
            if ($approved) {
                $title = '官网审核通过';
                $content = "官网「{$name}」这次发布的内容已经通过平台审核，已经正式上线。";
            } else {
                $title = '官网审核没通过';
                $content = "官网「{$name}」这次发布的内容没有通过平台审核，原因：".mb_substr($reason, 0, 300).'。请按原因修改后重新发布。';
            }
            Jdy2Notify::send($cid, $owner > 0 ? [$owner] : [], true, $title, $content, '/website/overview',
                "site:{$cid}:safety:{$reviewId}:".($approved ? 'ok' : 'rejected'), '平台审核', $approved ? 'normal' : 'important');
        } catch (Throwable $e) {
            Log::warning('site.safety.notify_failed', ['review_id' => $reviewId, 'error' => class_basename($e)]);
        }
    }
}
