<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\Clock;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use App\Modules\Coop\Support\Rate;
use App\Modules\Coop\Support\Sensitive;
use Illuminate\Support\Facades\DB;

/**
 * 临时对话（P3 §4.1）：本服务自存会话，不进 crontab 消息中心（那是一对多广播 + 收件箱，鉴权也撑不住私聊，study/13）。
 *  - 类型：outreach（邀约受限会话：企业回复前伙伴只能发那 1 条）、cooperation（一条合作一个）；
 *  - 页面打开时前端 5 秒短轮询 after_id；离线 10 分钟未读 → Notifier 站内信「XX 给你发了新消息」（1 小时内合并，不含正文）；
 *  - 合作建立前识别到联系方式就打码 + 提醒；伙伴累计 3 次发 chat.contact_leak_suspected；合作建立后不打码只留痕；
 *  - 留存（Q15）：合作结束只读 30 天 → 归档保留 180 天后删消息；举报证据另存快照 3 年。
 */
final class ChatService
{
    /** 会话存在就返回，不存在就建 */
    public function openFor(string $type, int $refId, int $companyId, int $subjectId, ?int $companyUserId, ?int $partnerUserId, string $status): int
    {
        $c = DB::table('pd_conversations')->where('type', $type)->where('ref_id', $refId)->first();
        if ($c) {
            return (int) $c->id;
        }
        $pc = DB::table('pd_listings')->where('subject_id', $subjectId)->value('company_id')
            ?? (app(\App\Modules\Coop\Ports\PartnerPort::class)->subject($subjectId)['company_id'] ?? null);

        return DB::table('pd_conversations')->insertGetId([
            'type' => $type, 'ref_id' => $refId, 'company_id' => $companyId, 'subject_id' => $subjectId, 'partner_company_id' => $pc,
            'status' => $status, 'company_user_id' => $companyUserId, 'partner_user_id' => $partnerUserId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function setStatus(int $convId, string $status): void
    {
        if (! $convId) {
            return;
        }
        $upd = ['status' => $status, 'updated_at' => now()];
        if ($status === 'readonly') {
            $upd['readonly_at'] = now();
            $upd['archive_at'] = Clock::now()->addDays(Cfg::int('chat_readonly_days'));
        }
        DB::table('pd_conversations')->where('id', $convId)->whereNotIn('status', ['archived'])->update($upd);
    }

    /** 邀约转成合作申请后，原受限会话直接变成这条合作的会话（聊天记录连续） */
    public function relinkToCooperation(int $convId, int $coopId): void
    {
        if ($convId && ! DB::table('pd_conversations')->where('type', 'cooperation')->where('ref_id', $coopId)->exists()) {
            DB::table('pd_conversations')->where('id', $convId)->update(['type' => 'cooperation', 'ref_id' => $coopId, 'status' => 'open', 'readonly_at' => null, 'archive_at' => null, 'updated_at' => now()]);
        }
    }

    /** 合作状态变化联动会话：终态 → 只读（30 天后归档）；冻结 → 只读；解冻 → 开放 */
    public function syncWithCooperation(int $coopId, string $status): void
    {
        $c = DB::table('pd_conversations')->where('type', 'cooperation')->where('ref_id', $coopId)->first();
        if (! $c) {
            return;
        }
        if (in_array($status, CoopService::TERMINAL, true) || $status === 'frozen') {
            $this->setStatus((int) $c->id, 'readonly');
        } elseif (in_array($status, ['accepted', 'pending', 'need_info', 'disputed'], true) && $c->status !== 'archived') {
            DB::table('pd_conversations')->where('id', $c->id)->update(['status' => 'open', 'readonly_at' => null, 'archive_at' => null, 'updated_at' => now()]);
        }
        if ($status === 'accepted') {
            $this->post((int) $c->id, 'system', null, 'card', '合作已建立，联系方式不再打码（全部留痕）', null, null);
        }
    }

    public function systemPost(int $convId, string $side, ?int $userId, string $text): int
    {
        return $this->post($convId, $side, $userId, 'text', $text, null, null);
    }

    private function post(int $convId, string $side, ?int $userId, string $kind, ?string $body, ?string $fileId, ?string $fileName, bool $masked = false, ?string $flags = null): int
    {
        $id = DB::table('pd_messages')->insertGetId(['conversation_id' => $convId, 'sender_side' => $side, 'sender_user_id' => $userId, 'kind' => $kind,
            'body' => $body, 'file_id' => $fileId, 'file_name' => $fileName, 'masked' => $masked, 'risk_flags' => $flags, 'created_at' => now()]);
        $upd = ['last_message_id' => $id, 'last_message_at' => now(), 'updated_at' => now()];
        if ($side === 'company') {
            $upd['company_last_read_id'] = $id;
        } elseif ($side === 'partner') {
            $upd['partner_last_read_id'] = $id;
        }
        DB::table('pd_conversations')->where('id', $convId)->update($upd);

        return $id;
    }

    /** 当前请求是会话的哪一方（企业 / 伙伴）；都不是就 404（跨企业读不到） */
    public function sideOf(Ctx $ctx, object $c): string
    {
        if ((int) $c->company_id === $ctx->companyId) {
            return 'company';
        }
        $s = $ctx->subject();
        if ($s && (int) $s['id'] === (int) $c->subject_id) {
            $ctx->requirePartnerCoop();

            return 'partner';
        }
        throw CoopException::notFound('会话不存在');
    }

    public function conv(int $id): object
    {
        $c = DB::table('pd_conversations')->find($id);
        if (! $c) {
            throw CoopException::notFound('会话不存在');
        }

        return $c;
    }

    public function listFor(Ctx $ctx, string $side): array
    {
        $qb = DB::table('pd_conversations')->whereIn('status', ['restricted', 'open', 'readonly']);
        $side === 'company' ? $qb->where('company_id', $ctx->companyId) : $qb->where('subject_id', $ctx->requirePartnerCoop());
        $coop = app(CoopService::class);

        return ['items' => $qb->orderByDesc('last_message_at')->limit(200)->get()->map(function ($c) use ($side, $coop) {
            $read = $side === 'company' ? $c->company_last_read_id : $c->partner_last_read_id;
            $unread = DB::table('pd_messages')->where('conversation_id', $c->id)->where('id', '>', $read)->where('sender_side', '!=', $side)->count();
            $name = $side === 'company' ? $coop->partnerName((int) $c->subject_id) : $coop->companyName((int) $c->company_id);
            if ($side === 'partner' && $c->type === 'outreach') {
                $o = DB::table('pd_outreaches')->find($c->ref_id);
                if ($o && ! in_array($o->status, ['intent', 'applied'], true) && $o->source !== 'lead') {
                    $name = \App\Modules\Coop\Support\Mask::companyName($name);
                }
            }
            $last = $c->last_message_id ? DB::table('pd_messages')->find($c->last_message_id) : null;

            return ['id' => (int) $c->id, 'type' => $c->type, 'ref_id' => (int) $c->ref_id, 'status' => $c->status, 'counterpart' => $name,
                'unread' => $unread, 'last_message' => $last ? mb_substr((string) ($last->kind === 'text' || $last->kind === 'card' ? $last->body : '['.($last->kind === 'image' ? '图片' : '文件').']'), 0, 60) : null,
                'last_message_at' => $c->last_message_at];
        })->all()];
    }

    public function unreadCount(Ctx $ctx, string $side): int
    {
        $qb = DB::table('pd_conversations')->whereIn('status', ['restricted', 'open', 'readonly']);
        if ($side === 'company') {
            $qb->where('company_id', $ctx->companyId);
        } else {
            $s = $ctx->subject();
            if (! $s) {
                return 0;
            }
            $qb->where('subject_id', $s['id']);
        }
        $n = 0;
        foreach ($qb->get(['id', 'company_last_read_id', 'partner_last_read_id']) as $c) {
            $read = $side === 'company' ? $c->company_last_read_id : $c->partner_last_read_id;
            $n += DB::table('pd_messages')->where('conversation_id', $c->id)->where('id', '>', $read)->where('sender_side', '!=', $side)->count();
        }

        return $n;
    }

    public function messages(Ctx $ctx, int $convId, array $q): array
    {
        $c = $this->conv($convId);
        $side = $this->sideOf($ctx, $c);
        if ($c->status === 'archived') {
            throw CoopException::state('archived', [], '会话已归档');
        }
        $qb = DB::table('pd_messages')->where('conversation_id', $convId);
        if (! empty($q['after_id'])) {
            $qb->where('id', '>', (int) $q['after_id'])->orderBy('id');
        } elseif (! empty($q['before_id'])) {
            $qb->where('id', '<', (int) $q['before_id'])->orderByDesc('id');
        } else {
            $qb->orderByDesc('id');
        }
        $rows = $qb->limit(min(100, max(1, (int) ($q['limit'] ?? 50))))->get();
        if (empty($q['after_id'])) {
            $rows = $rows->reverse()->values();
        }
        $otherRead = $side === 'company' ? (int) $c->partner_last_read_id : (int) $c->company_last_read_id;

        return [
            'conversation' => ['id' => (int) $c->id, 'type' => $c->type, 'ref_id' => (int) $c->ref_id, 'status' => $c->status, 'my_side' => $side,
                'can_send' => $this->canSend($c, $side), 'masking' => $this->masking($c), 'show_intent_bar' => $side === 'company' && $c->type === 'outreach'
                    && DB::table('pd_outreaches')->where('id', $c->ref_id)->where('status', 'pending')->exists(),
                'other_read_id' => $otherRead],
            'items' => $rows->map(fn ($m) => [
                'id' => (int) $m->id, 'side' => $m->sender_side, 'mine' => $m->sender_side === $side, 'kind' => $m->kind, 'body' => $m->body,
                'file' => $m->file_id ? ['file_id' => $m->file_id, 'name' => $m->file_name, 'url' => config('coop.file_url').'/'.rawurlencode($m->file_id)] : null,
                'masked' => (bool) $m->masked, 'created_at' => $m->created_at, 'read' => $m->sender_side === $side && (int) $m->id <= $otherRead,
            ])->all(),
        ];
    }

    private function canSend(object $c, string $side): bool
    {
        if (! in_array($c->status, ['restricted', 'open'], true)) {
            return false;
        }
        if ($c->status === 'restricted' && $side === 'partner') {
            return DB::table('pd_messages')->where('conversation_id', $c->id)->where('sender_side', 'company')->exists();
        }

        return true;
    }

    /** 合作建立前打码：邀约会话、以及合作还没成立（待答复 / 待补充）的会话 */
    private function masking(object $c): bool
    {
        if ($c->type === 'outreach') {
            return true;
        }
        $coop = DB::table('pd_cooperations')->find($c->ref_id);

        return ! $coop || $coop->accepted_at === null;
    }

    /** @param array<string, mixed> $d */
    public function send(Ctx $ctx, int $convId, array $d): array
    {
        $c = $this->conv($convId);
        $side = $this->sideOf($ctx, $c);
        if ($side === 'company') {
            $ctx->requireCompanyManage();
        }
        if (! in_array($c->status, ['restricted', 'open'], true)) {
            throw CoopException::state($c->status, ['open'], '会话已只读');
        }
        if (DB::table('pd_blocks')->where('company_id', $c->company_id)->where('subject_id', $c->subject_id)->exists() && $this->masking($c)) {
            throw CoopException::rule('BLOCKED', '双方存在拉黑关系，会话只读');
        }
        if (! $this->canSend($c, $side)) {
            throw CoopException::rule('RESTRICTED', '企业回复前只能发送这 1 条邀约');
        }
        $kind = (string) ($d['kind'] ?? 'text');
        if (! in_array($kind, ['text', 'image', 'file'], true)) {
            throw CoopException::invalid(['kind' => ['消息类型不对']]);
        }
        $body = $kind === 'text' ? trim((string) ($d['body'] ?? '')) : null;
        if ($kind === 'text' && ($body === '' || mb_strlen($body) > 2000)) {
            throw CoopException::invalid(['body' => ['消息 1–2000 字']]);
        }
        $fileId = $kind !== 'text' ? trim((string) ($d['file_id'] ?? '')) : null;
        if ($kind !== 'text' && $fileId === '') {
            throw CoopException::invalid(['file_id' => ['请先上传文件']]);
        }
        $who = $side === 'company' ? 'company:'.$c->company_id : 'subject:'.$c->subject_id;
        // 频率：每分钟 ≤ 20；对方未回复前最多连发 5 条；文件每天 ≤ 50
        Rate::hit($who, 'chat_minute', Rate::minute(), Cfg::int('chat_per_minute'), '每分钟消息数');
        $tail = DB::table('pd_messages')->where('conversation_id', $convId)->whereIn('sender_side', ['company', 'partner'])->orderByDesc('id')->limit(Cfg::int('chat_unreplied_max'))->pluck('sender_side');
        if ($tail->count() >= Cfg::int('chat_unreplied_max') && $tail->every(fn ($s) => $s === $side)) {
            throw CoopException::rule('WAIT_REPLY', '对方回复前最多连发 '.Cfg::int('chat_unreplied_max').' 条');
        }
        if ($kind !== 'text') {
            Rate::hit($who, 'chat_files', Rate::day(), Cfg::int('chat_files_daily'), '每天发送文件数');
        }
        $masked = false;
        $flags = null;
        if ($kind === 'text') {
            if ($this->masking($c)) {
                [$body, $masked] = Sensitive::mask($body);
            } elseif (Sensitive::hasContact($body)) {
                $flags = 'contact';   // 合作后不打码，只留痕
            }
        }
        $first = $side === 'partner' && ! DB::table('pd_messages')->where('conversation_id', $convId)->where('sender_side', 'partner')->exists();
        $mid = $this->post($convId, $side, $ctx->userId, $kind, $body, $fileId, $kind !== 'text' ? mb_substr((string) ($d['file_name'] ?? ''), 0, 200) : null, $masked, $masked ? 'contact_masked' : $flags);
        if ($fileId) {
            // 对话文件共享给对方企业（经 A 的文件代理带水印查看）
            $partnerCompany = \App\Modules\Coop\Support\CoopFiles::partnerCompany((int) $c->subject_id);
            [$owner, $to] = $side === 'company' ? [(int) $c->company_id, $partnerCompany] : [$partnerCompany, (int) $c->company_id];
            \App\Modules\Coop\Support\CoopFiles::share([$fileId], $owner, $to, 'coop_message', $mid, (int) $c->subject_id, $ctx->userId);
        }
        $upd = [$side === 'company' ? 'company_user_id' : 'partner_user_id' => $ctx->userId];
        if ($side === 'company' && $c->status === 'restricted') {
            $upd['status'] = 'open';   // 企业回复后解除「只能发 1 条」
        }
        DB::table('pd_conversations')->where('id', $convId)->update($upd);
        if ($masked && $side === 'partner') {
            DB::table('pd_conversations')->where('id', $convId)->increment('leak_count');
            $count = (int) DB::table('pd_conversations')->where('id', $convId)->value('leak_count');
            $th = max(1, Cfg::int('chat_leak_threshold'));
            if ($count % $th === 0) {
                Bus::emit('chat.contact_leak_suspected', 'chat.contact_leak_suspected:'.$convId.':'.$count, (int) $c->subject_id, null, (int) $c->company_id, 'conversation', $convId,
                    ['session_id' => $convId, 'count' => $count]);
            }
        }
        if ($first) {
            $firstCompany = DB::table('pd_messages')->where('conversation_id', $convId)->where('sender_side', 'company')->orderBy('id')->first();
            if ($firstCompany) {
                Bus::emit('chat.first_replied', 'chat.first_replied:'.$convId, (int) $c->subject_id, null, (int) $c->company_id, 'conversation', $convId, [
                    'session_id' => $convId, 'first_msg_at' => Clock::parse((string) $firstCompany->created_at)->toIso8601String(), 'first_reply_at' => Clock::now()->toIso8601String(),
                    'work_minutes' => intdiv(Clock::workSecondsBetween(Clock::parse((string) $firstCompany->created_at), Clock::now(), true), 60),
                ]);
            }
        }

        return ['id' => $mid, 'masked' => $masked, 'hint' => $masked ? '合作建立前请通过平台沟通，联系方式已隐藏' : null,
            'file_hint' => $kind !== 'text' ? '请勿发送身份证、银行卡等个人敏感信息' : null];
    }

    public function read(Ctx $ctx, int $convId): array
    {
        $c = $this->conv($convId);
        $side = $this->sideOf($ctx, $c);
        DB::table('pd_conversations')->where('id', $convId)->update([$side === 'company' ? 'company_last_read_id' : 'partner_last_read_id' => (int) $c->last_message_id]);

        return ['read_id' => (int) $c->last_message_id];
    }

    /** 每 10 分钟：对方 10 分钟未读 → 站内信提醒（1 小时内同一会话只提醒一次；不带正文） */
    public function offlineNotify(): int
    {
        $n = 0;
        $cut = Clock::now()->subMinutes(Cfg::int('offline_notify_minutes'));
        $merge = Clock::now()->subMinutes(Cfg::int('offline_merge_minutes'));
        $coop = app(CoopService::class);
        $rows = DB::table('pd_conversations')->whereIn('status', ['restricted', 'open'])->where('last_message_at', '<=', $cut)->where('last_message_at', '>=', Clock::now()->subDays(2))->limit(500)->get();
        foreach ($rows as $c) {
            foreach (['company', 'partner'] as $side) {
                $read = $side === 'company' ? $c->company_last_read_id : $c->partner_last_read_id;
                $notified = $side === 'company' ? $c->company_notified_at : $c->partner_notified_at;
                $unread = DB::table('pd_messages')->where('conversation_id', $c->id)->where('id', '>', $read)->whereNotIn('sender_side', [$side, 'system'])->exists();
                if (! $unread || ($notified && ($notified >= $c->last_message_at || $notified >= $merge))) {
                    continue;
                }
                DB::table('pd_conversations')->where('id', $c->id)->update([$side.'_notified_at' => now()]);
                if ($side === 'company') {
                    Bus::toCompany((int) $c->company_id, $c->company_user_id ? (int) $c->company_user_id : null, 'chat.unread',
                        ['conversation_id' => (int) $c->id, 'from' => $coop->partnerName((int) $c->subject_id)], ['inbox']);
                } else {
                    $to = $c->partner_user_id && $c->partner_company_id ? [['company_id' => (int) $c->partner_company_id, 'user_id' => (int) $c->partner_user_id]] : null;
                    $to
                        ? app(NotifyPort::class)->notify('chat.unread', $to, ['conversation_id' => (int) $c->id, 'from' => '企业客户', 'link' => config('coop.links.partner_customers').'?conversation='.$c->id], ['inbox'])
                        : Bus::toPartner((int) $c->subject_id, $c->partner_company_id ? (int) $c->partner_company_id : null, 'chat.unread', ['conversation_id' => (int) $c->id, 'from' => '企业客户'], ['inbox']);
                }
                $n++;
            }
        }

        return $n;
    }

    /** 每天 03:00：只读满 30 天归档；归档满 180 天删消息；举报证据满 3 年清掉快照 */
    public function retention(): array
    {
        $now = Clock::now();
        $archived = DB::table('pd_conversations')->where('status', 'readonly')->whereNotNull('archive_at')->where('archive_at', '<=', $now)
            ->update(['status' => 'archived', 'purge_at' => $now->addDays(Cfg::int('chat_archive_keep_days')), 'updated_at' => now()]);
        $purged = 0;
        foreach (DB::table('pd_conversations')->where('status', 'archived')->whereNotNull('purge_at')->where('purge_at', '<=', $now)->limit(200)->pluck('id') as $id) {
            $purged += DB::table('pd_messages')->where('conversation_id', $id)->delete();
            DB::table('pd_conversations')->where('id', $id)->update(['purge_at' => null, 'last_message_id' => null]);
        }
        $evidence = DB::table('pd_reports')->whereNotNull('evidence_purge_at')->where('evidence_purge_at', '<=', $now)->update(['evidence_json' => null, 'evidence_purge_at' => null]);

        return ['archived' => $archived, 'purged_messages' => $purged, 'evidence_purged' => $evidence];
    }

    /** 平台查看会话：只在处理举报 / 争议时，写审计 */
    public function adminView(int $convId, int $adminId, string $reason, ?string $ip): array
    {
        $c = $this->conv($convId);
        $related = DB::table('pd_reports')->where('target_type', 'message')->whereIn('target_id', DB::table('pd_messages')->where('conversation_id', $convId)->pluck('id'))->exists()
            || ($c->type === 'cooperation' && DB::table('pd_coop_events')->where('cooperation_id', $c->ref_id)->where('event_type', 'disputed')->exists())
            || ($c->type === 'outreach' && DB::table('pd_reports')->where('target_type', 'outreach')->where('target_id', $c->ref_id)->exists());
        if (! $related) {
            throw CoopException::rule('NOT_RELATED', '只有关联举报或争议的会话才能查看');
        }
        DB::table('pd_audit_logs')->insert(['actor_user_id' => $adminId, 'action' => 'view_conversation', 'ref_type' => 'conversation', 'ref_id' => $convId,
            'note' => mb_substr($reason, 0, 500), 'ip' => $ip, 'created_at' => now()]);

        return ['conversation' => (array) $c, 'items' => DB::table('pd_messages')->where('conversation_id', $convId)->orderBy('id')->limit(2000)->get()->map(fn ($m) => (array) $m)->all()];
    }

    /** 举报消息的证据快照：前后各 20 条 */
    public function snapshotAround(int $messageId): array
    {
        $m = DB::table('pd_messages')->find($messageId);
        if (! $m) {
            return [];
        }
        $before = DB::table('pd_messages')->where('conversation_id', $m->conversation_id)->where('id', '<', $messageId)->orderByDesc('id')->limit(20)->get()->reverse();
        $after = DB::table('pd_messages')->where('conversation_id', $m->conversation_id)->where('id', '>', $messageId)->orderBy('id')->limit(20)->get();

        return ['conversation_id' => (int) $m->conversation_id, 'target' => (array) $m,
            'messages' => $before->merge([$m])->merge($after)->map(fn ($x) => ['id' => $x->id, 'side' => $x->sender_side, 'user_id' => $x->sender_user_id, 'kind' => $x->kind,
                'body' => $x->body, 'file_id' => $x->file_id, 'at' => $x->created_at])->values()->all()];
    }
}
