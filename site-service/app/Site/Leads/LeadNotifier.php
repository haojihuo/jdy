<?php

namespace App\Site\Leads;

use App\Site\Models\Site;
use App\Support\Jdy2Notify;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 新增文件（G7 2026-12-19，缺口第 10 项「不发通知」）：官网留言的站内信。
 *
 *   - 留言存进表单了 → 通知网站负责人（站点 owner）和企业管理员：有新留言，点开直接到留言表单；
 *   - 表单拒收 / 自动补写放弃 → 同样的人：有一条留言没存进去，去「官网概览 → 没送达的留言」处理。
 *
 * 每条留言、每种结果只发一次（键 site:<企业>:lead:<日志号>:ok|failed）。在网页请求里调用时放到响应发出以后再发，
 * 访客提交不会因为通知变慢；发不出去只记日志。
 */
final class LeadNotifier
{
    /** @param  array<string, mixed>  $lead */
    public static function delivered(Site $site, array $lead, int $logId): void
    {
        $sys = (int) ($lead['system_id'] ?? 0);
        $col = (int) ($lead['column_id'] ?? 0);
        $name = self::siteName($site);
        self::later($site, '官网有新留言',
            "官网「{$name}」收到一条新留言，已经存进留言表单。请尽快联系对方。",
            $sys > 0 && $col > 0 ? "/cube/system-manage?systemId={$sys}&columnId={$col}" : '/website/overview',
            "site:{$site->company_id}:lead:{$logId}:ok", 'important');
    }

    public static function failed(Site $site, int $logId, string $reason): void
    {
        $name = self::siteName($site);
        $why = $reason === 'gave_up' ? '表单一直写不进去，自动重试已停止' : '留言表单拒收了（可能表单被删了或字段改了）';
        self::later($site, '有一条官网留言没存进表单',
            "官网「{$name}」有一条留言没存进表单：{$why}。留言内容还在，请到「官网 → 概览 → 没送达的留言」查看，修好表单后重新投递，或直接联系对方。",
            '/website/overview', "site:{$site->company_id}:lead:{$logId}:failed", 'urgent');
    }

    private static function siteName(Site $site): string
    {
        $s = is_array($site->settings) ? $site->settings : [];
        $name = trim((string) ($s['brand']['name'] ?? $s['info']['company'] ?? ''));

        return $name !== '' ? mb_substr($name, 0, 30) : (string) $site->slug;
    }

    private static function later(Site $site, string $title, string $content, string $link, string $key, string $level): void
    {
        $cid = (int) $site->company_id;
        $owner = (int) ($site->owner_user_id ?? 0);
        $send = static function () use ($cid, $owner, $title, $content, $link, $key, $level): void {
            try {
                Jdy2Notify::send($cid, $owner > 0 ? [$owner] : [], true, $title, $content, $link, $key, '官网留言', $level);
            } catch (Throwable $e) {
                Log::warning('site.lead.notify_failed', ['company_id' => $cid, 'error' => class_basename($e)]);
            }
        };
        try {
            if (app()->runningInConsole()) {
                $send();
            } else {
                app()->terminating($send);
            }
        } catch (Throwable $e) {
            Log::warning('site.lead.notify_failed', ['company_id' => $cid, 'error' => class_basename($e)]);
        }
    }
}
