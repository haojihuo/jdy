<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 通知与待办（契约 §4.2）。notify 只落 mkt_notifications，market:notify-dispatch（每分钟）外发，调用方不会被下游拖慢。
 *
 *   notify($event, $to, $vars, $channels)
 *     $to：[{company_id, user_id}] 或 [{company_id, role:'SUPER_ADMIN'|'FINANCE'}]；role 行要靠站内信服务按角色展开
 *          （market 没有租户库权限，查不到企业超管；配了 MARKET_NOTIFY_INBOX_URL 时把 role 原样带给 crontab，由它展开，见交接单）
 *     $vars：title / content / link / ref（同一人同一事件同一 ref 10 分钟内只发一条）
 *   todo($kind, $companyId, $userId, $title, $link, $refKey)：同 refKey 只建一次；resolveTodo($refKey) 关闭
 */
final class Notifier
{
    public function notify(string $event, array $to, array $vars, array $channels = ['inbox']): void
    {
        $title = (string) ($vars['title'] ?? $event);
        $ref = isset($vars['ref']) ? mb_substr((string) $vars['ref'], 0, 128) : null;
        foreach ($to as $r) {
            $cid = (int) ($r['company_id'] ?? 0);
            $uid = isset($r['user_id']) && (int) $r['user_id'] > 0 ? (int) $r['user_id'] : null;
            $role = $uid === null ? strtoupper((string) ($r['role'] ?? 'SUPER_ADMIN')) : null;
            foreach (array_intersect($channels, ['inbox', 'sms']) as $ch) {
                if ($ref !== null && DB::table('mkt_notifications')->where('event', $event)->where('company_id', $cid)->where('user_id', $uid)->where('role', $role)
                    ->where('channel', $ch)->where('ref', $ref)->where('created_at', '>=', Clock::now()->subMinutes(10)->format('Y-m-d H:i:s'))->exists()) {
                    continue;
                }
                DB::table('mkt_notifications')->insert([
                    'event' => mb_substr($event, 0, 64), 'channel' => $ch, 'company_id' => $cid, 'user_id' => $uid, 'role' => $role,
                    'title' => mb_substr($title, 0, 255), 'content' => (string) ($vars['content'] ?? ''), 'link' => isset($vars['link']) ? mb_substr((string) $vars['link'], 0, 255) : null,
                    'ref' => $ref, 'status' => 'PENDING', 'next_at' => Clock::ts(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function todo(string $kind, int $companyId, ?int $userId, string $title, string $link, ?string $refKey = null): void
    {
        DB::table('mkt_todos')->insertOrIgnore([
            'kind' => mb_substr($kind, 0, 48), 'company_id' => $companyId, 'user_id' => $userId, 'title' => mb_substr($title, 0, 255),
            'link' => mb_substr($link, 0, 255), 'ref_key' => $refKey !== null ? mb_substr($refKey, 0, 128) : null, 'status' => 'OPEN',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function resolveTodo(string $refKey): void
    {
        DB::table('mkt_todos')->where('ref_key', mb_substr($refKey, 0, 128))->where('status', 'OPEN')->update(['status' => 'DONE', 'resolved_at' => now(), 'updated_at' => now()]);
    }

    /** market:notify-dispatch：站内信发 crontab 内部接口；地址没配 = NOT_SENT（只留待办），不算失败 */
    public function dispatch(int $limit = 200): array
    {
        $stats = ['sent' => 0, 'not_sent' => 0, 'failed' => 0];
        $url = (string) config('market.notify.inbox_url');
        foreach (DB::table('mkt_notifications')->where('status', 'PENDING')->where('next_at', '<=', Clock::ts())->orderBy('id')->limit($limit)->get() as $n) {
            if ($url === '' || $n->channel !== 'inbox') {
                DB::table('mkt_notifications')->where('id', $n->id)->update(['status' => 'NOT_SENT', 'reason' => $url === '' ? 'NOT_CONFIGURED' : 'CHANNEL_UNSUPPORTED', 'updated_at' => now()]);
                $stats['not_sent']++;

                continue;
            }
            try {
                $res = Http::timeout((int) config('market.notify.timeout', 5))->acceptJson()->withHeaders([
                    'X-Internal-Service-Token' => (string) config('market.notify.internal_service_token'), 'X-Service-Name' => 'market-service',
                ])->post(...($n->user_id === null && (int) $n->company_id > 0
                    // jdy2-g7: 按角色发（企业超管 / 财务）：单人接口只认 user_id、一直 400；改走统一通知接口，由它找企业管理员
                    ? [preg_replace('#jdy2_partner_notify\\.php$#', 'jdy2_notify.php', $url), ['company_id' => (int) $n->company_id, 'to_admins' => true,
                        'title' => $n->title, 'content' => (string) $n->content !== '' ? (string) $n->content : (string) $n->title, 'link' => (string) $n->link,
                        'source' => '应用市场', 'idempotency_key' => 'mkt-notify-'.$n->id]]
                    : [$url, array_filter(['company_id' => (int) $n->company_id, 'user_id' => $n->user_id !== null ? (int) $n->user_id : null,
                        'role' => $n->role !== null ? strtolower((string) $n->role) : null, 'title' => $n->title, 'content' => (string) $n->content, 'link' => (string) $n->link], static fn ($v) => $v !== null)]));
                if (! $res->successful()) {
                    throw new \RuntimeException('HTTP '.$res->status());
                }
                DB::table('mkt_notifications')->where('id', $n->id)->update(['status' => 'SENT', 'sent_at' => now(), 'tries' => $n->tries + 1, 'updated_at' => now()]);
                $stats['sent']++;
            } catch (Throwable $e) {
                $tries = (int) $n->tries + 1;
                $final = $tries >= (int) config('market.notify.max_tries', 3);
                DB::table('mkt_notifications')->where('id', $n->id)->update(['status' => $final ? 'FAILED' : 'PENDING', 'tries' => $tries, 'error' => mb_substr($e->getMessage(), 0, 500),
                    'next_at' => Clock::now()->addMinutes([1, 5, 15][min($tries - 1, 2)])->format('Y-m-d H:i:s'), 'updated_at' => now()]);
                if ($final) {
                    Log::error('market.notify_failed', ['id' => $n->id, 'event' => $n->event, 'error' => $e->getMessage()]);
                }
                $stats['failed']++;
            }
        }

        return $stats;
    }
}
