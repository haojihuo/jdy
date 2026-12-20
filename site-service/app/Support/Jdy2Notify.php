<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 新增文件（G7 2026-12-19，缺口第 10 项「不发通知」，与 workflow-service 的 App\Jdy2\Jdy2Notify 同一份写法）：调平台统一的「发通知」接口
 * （crontab 的 web/jdy2_notify.php，本机 127.0.0.1:9217，X-Internal-Service-Token）。
 *
 * 规矩：
 *   - 永远不抛错：发不出去只记日志，审批 / 提交照常；
 *   - 同一件事只发一次：先在本服务缓存里占一个键（30 天），对方接口也按「键 + 收件人」再去重一次；发失败就把键让出来，下次还能补发；
 *   - 口令没配就不发（记一条 info）。
 */
final class Jdy2Notify
{
    public const URL = 'http://127.0.0.1:9217/web/jdy2_notify.php';

    /** 测试用：设成闭包就不真的发，改为调它 */
    public static ?\Closure $fake = null;

    /**
     * @param  list<int>  $userIds
     */
    public static function send(int $companyId, array $userIds, bool $toAdmins, string $title, string $content, string $link, string $key, string $source = '官网留言', string $level = 'normal'): bool
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $u): bool => $u > 0)));
        if ($companyId <= 0 || ($userIds === [] && ! $toAdmins)) {
            return false;
        }
        $cacheKey = 'jdy2:notify:'.sha1($key.'|'.implode(',', $userIds).'|'.($toAdmins ? 'a' : ''));
        try {
            if (! Cache::add($cacheKey, 1, now()->addDays(30))) {
                return true;
            }
        } catch (Throwable) {
            // 缓存不可用：靠对方接口去重
        }
        $body = [
            'company_id' => $companyId,
            'user_ids' => $userIds,
            'to_admins' => $toAdmins,
            'title' => mb_substr($title, 0, 100),
            'content' => mb_substr($content, 0, 2000),
            'link' => $link,
            'level' => $level,
            'source' => $source,
            'idempotency_key' => mb_substr($key, 0, 160),
        ];
        $ok = false;
        try {
            if (self::$fake !== null) {
                $ok = (bool) (self::$fake)($body);
            } else {
                $token = (string) config('jdy2_internal.internal_service_token', '');
                if ($token === '') {
                    Log::info('jdy2.notify.not_configured', ['key' => $key]);
                    self::release($cacheKey);

                    return false;
                }
                $res = Http::timeout(4)->connectTimeout(1)->acceptJson()
                    ->withHeaders(['X-Internal-Service-Token' => $token, 'X-Service-Name' => 'site-service'])
                    ->post(self::URL, $body);
                $ok = $res->successful() && $res->json('ok') === true;
                if (! $ok) {
                    Log::warning('jdy2.notify.failed', ['key' => $key, 'status' => $res->status(), 'error' => mb_substr((string) $res->json('error'), 0, 60)]);
                }
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.notify.failed', ['key' => $key, 'error' => class_basename($e)]);
            $ok = false;
        }
        if (! $ok) {
            self::release($cacheKey);
        }

        return $ok;
    }

    private static function release(string $cacheKey): void
    {
        try {
            Cache::forget($cacheKey);
        } catch (Throwable) {
        }
    }
}
