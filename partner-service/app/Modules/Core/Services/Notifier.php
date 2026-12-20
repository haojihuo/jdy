<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 契约 §4 / Z16：待办 + 通知外发箱。这里只落库，真正发送由 partner:notify-dispatch（每分钟）做，所以调用方不会被下游拖慢。
 *
 * notify($event, $to, $vars, $channels)
 *   $to：[{company_id, user_id?} | {company_id, role?} | {company_id, user_id?, email?}]；role 取团队角色
 *        SUPER_ADMIN / PARTNER_ADMIN / COOP_MANAGER / DELEGATE_STAFF / FINANCE，或 PLATFORM_ADMIN（平台审核人，company_id 填 0 即可）
 *   $vars：模板变量；另认 title / content / link（没有模板时直接用；都没有则用 NotifyDefaults 的默认文案）、ref（合并与去重的业务键）
 *   $channels：inbox / sms / email 的子集
 * 模板在 pt_notify_templates（按 event），平台可改文案；模板关掉（enabled=0）的事件不发。
 * 同一人同一事件同一 ref 10 分钟内合并成一条；夜间（22:00–08:00）短信延后到 08:00（Z16）。
 */
class Notifier
{
    public const CHANNELS = ['inbox', 'sms', 'email'];

    public function notify(string $event, array $to, array $vars, array $channels = ['inbox']): void
    {
        $tpl = DB::table('pt_notify_templates')->where('event', $event)->first();
        if ($tpl !== null && ! $tpl->enabled) {
            return;
        }
        $title = trim($this->render((string) ($tpl->title ?? ($vars['title'] ?? '')), $vars));
        $content = trim($this->render((string) ($tpl->content ?? ($vars['content'] ?? '')), $vars));
        if ($title === '' && $content === '') {
            [$title, $content] = NotifyDefaults::text($event, $vars);
        }
        // 只缺一半时互相补齐：收件箱接口要求标题和正文都不为空
        $title = $title !== '' ? $title : $content;
        $content = $content !== '' ? $content : $title;
        $link = NotifyDefaults::link($this->render((string) ($vars['link'] ?? ($tpl->link ?? '')), $vars));
        $ref = (string) ($vars['ref'] ?? '');
        $now = Clock::now();
        $mergeSince = $now->subMinutes((int) config('partner.notify.merge_minutes', 10));

        foreach ($to as $r) {
            $companyId = (int) ($r['company_id'] ?? 0);
            $userId = isset($r['user_id']) && (int) $r['user_id'] > 0 ? (int) $r['user_id'] : null;
            $role = $userId === null ? strtoupper((string) ($r['role'] ?? 'SUPER_ADMIN')) : null;
            foreach (array_values(array_intersect($channels, self::CHANNELS)) as $channel) {
                $mergeKey = mb_substr(implode('|', [$event, $companyId, $userId ?? '', $role ?? '', $channel, $ref]), 0, 191);
                $existing = DB::table('pt_notify_outbox')->where('merge_key', $mergeKey)->where('status', 'PENDING')->whereNull('parent_id')
                    ->where('created_at', '>=', $mergeSince)->first();
                if ($existing !== null) {
                    DB::table('pt_notify_outbox')->where('id', $existing->id)->update(['merged_count' => DB::raw('merged_count + 1'), 'updated_at' => now()]);

                    continue;
                }
                DB::table('pt_notify_outbox')->insert([
                    'event' => mb_substr($event, 0, 64),
                    'channel' => $channel,
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'role' => $role,
                    'email' => isset($r['email']) ? mb_substr((string) $r['email'], 0, 128) : null,
                    'title' => mb_substr($title, 0, 255),
                    'content' => $content,
                    'link' => mb_substr($link, 0, 255) ?: null,
                    'vars' => Clock::json($vars),
                    'sms_template' => $tpl->sms_template ?? ($vars['sms_template'] ?? $event),
                    'merge_key' => $mergeKey,
                    'merged_count' => 1,
                    'status' => 'PENDING',
                    'next_at' => $channel === 'sms' ? $this->smsTime($now) : $now,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /** 建待办（同一 refKey 只建一次，幂等；已完成的不会被重新打开） */
    public function todo(string $kind, int $companyId, ?int $userId, string $title, string $link, ?string $dueAt = null, ?string $refKey = null): void
    {
        $row = [
            'kind' => mb_substr($kind, 0, 48),
            'company_id' => $companyId,
            'user_id' => $userId,
            'title' => mb_substr($title, 0, 255),
            'link' => mb_substr($link, 0, 255),
            'due_at' => $dueAt,
            'ref_key' => $refKey !== null ? mb_substr($refKey, 0, 128) : null,
            'status' => 'OPEN',
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if ($refKey === null) {
            DB::table('pt_todos')->insert($row);

            return;
        }
        DB::table('pt_todos')->insertOrIgnore($row);
    }

    public function resolveTodo(string $refKey): void
    {
        DB::table('pt_todos')->where('ref_key', mb_substr($refKey, 0, 128))->where('status', 'OPEN')
            ->update(['status' => 'DONE', 'resolved_at' => now(), 'updated_at' => now()]);
    }

    private function render(string $tpl, array $vars): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', static function ($m) use ($vars) {
            $v = $vars[$m[1]] ?? null;

            return is_scalar($v) ? (string) $v : $m[0];
        }, $tpl);
    }

    /** 夜间（默认 22:00–08:00）短信延到 08:00 */
    private function smsTime(\Carbon\CarbonImmutable $now): \Carbon\CarbonImmutable
    {
        $start = (int) config('partner.notify.quiet_start', 22);
        $end = (int) config('partner.notify.quiet_end', 8);
        $h = (int) $now->format('G');
        if ($h >= $start) {
            return $now->addDay()->setTime($end, 0);
        }
        if ($h < $end) {
            return $now->setTime($end, 0);
        }

        return $now;
    }
}
