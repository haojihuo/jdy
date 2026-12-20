<?php

namespace App\Modules\Core\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * partner:notify-dispatch 的实现（Z16）：
 *   1. 角色行展开成具体的人（超管查只读库；其余团队角色查 pt_company_staff，并加上超管）；
 *   2. 站内信 → crontab 内部单人推送；短信 → users-service 内部通知短信（平台系统通知不计企业额度，不带 bill_company_id）；
 *      邮件 → 本服务 SMTP。地址没配 / 通道没开 = NOT_SENT（记原因，不算失败、不重试）。
 *   3. 失败原因写成看得懂的中文（NotifyFailure）。内容被拒收的立即 FAILED；临时故障按 partner.notify.retry_minutes 退避重试，
 *      站内信带去重编号（重试不会让人收到两条），最多约 4 小时；短信没有去重、也不该半天后才到，仍是 3 次。到次数后 FAILED 并记 error 日志（告警）。
 */
class NotifyDispatcher
{
    public function __construct(private readonly CompanyDirectory $companies) {}

    /** @return array{expanded:int, sent:int, not_sent:int, failed:int} */
    public function run(int $limit = 200): array
    {
        $stats = ['expanded' => 0, 'sent' => 0, 'not_sent' => 0, 'failed' => 0];
        $rows = DB::table('pt_notify_outbox')->where('status', 'PENDING')->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
            ->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            if ($row->user_id === null && $row->role !== null && $row->channel !== 'email') {
                $this->expand($row);
                $stats['expanded']++;

                continue;
            }
            $result = $this->deliver($row);
            $stats[$result]++;
        }

        return $stats;
    }

    private function expand(object $row): void
    {
        $users = $this->recipients((int) $row->company_id, (string) $row->role);
        if ($users === []) {
            DB::table('pt_notify_outbox')->where('id', $row->id)->update(['status' => 'NOT_SENT', 'reason' => 'NO_RECIPIENT', 'updated_at' => now()]);

            return;
        }
        DB::transaction(function () use ($row, $users) {
            foreach ($users as $uid) {
                if ($this->alreadyQueued($row, $uid)) {
                    continue; // 同一条通知发给多个团队角色、同一个人身兼几个角色时只发一次
                }
                $child = (array) $row;
                unset($child['id']);
                $child['user_id'] = $uid;
                $child['parent_id'] = $row->id;
                $child['merge_key'] = null;
                $child['created_at'] = now();
                $child['updated_at'] = now();
                DB::table('pt_notify_outbox')->insert($child);
            }
            DB::table('pt_notify_outbox')->where('id', $row->id)->update(['status' => 'EXPANDED', 'updated_at' => now()]);
        });
    }

    /** 同一批（10 分钟内）、同事件、同渠道、内容和变量完全一样的通知，这个人是否已经有一条 */
    private function alreadyQueued(object $row, int $userId): bool
    {
        $vars = json_decode((string) $row->vars, true);
        $same = DB::table('pt_notify_outbox')->where('event', $row->event)->where('channel', $row->channel)->where('company_id', $row->company_id)->where('user_id', $userId)
            ->where('title', $row->title)->where('created_at', '>=', now()->subMinutes(10))->get(['content', 'link', 'vars']);

        return $same->contains(static fn ($o) => (string) $o->content === (string) $row->content && (string) $o->link === (string) $row->link && json_decode((string) $o->vars, true) == $vars);
    }

    /** @return list<int> */
    public function recipients(int $companyId, string $role): array
    {
        if ($role === 'PLATFORM_ADMIN') {
            $ids = [];
            foreach ((array) config('partner.platform_company_ids') as $pid) {
                $ids = array_merge($ids, $this->companies->superAdmins((int) $pid));
            }

            return array_values(array_unique($ids));
        }
        $supers = $this->companies->superAdmins($companyId);
        if ($role === 'SUPER_ADMIN') {
            return $supers;
        }
        $staff = DB::table('pt_company_staff')->where('company_id', $companyId)->where('role', $role)->pluck('user_id')->map(fn ($v) => (int) $v)->all();

        return array_values(array_unique(array_merge($supers, $staff)));
    }

    /** @return 'sent'|'not_sent'|'failed' */
    private function deliver(object $row): string
    {
        $retry = true;
        try {
            [$ok, $reason, $retry] = match ($row->channel) {
                'inbox' => $this->sendInbox($row),
                'sms' => $this->sendSms($row),
                'email' => $this->sendEmail($row),
                default => [null, 'UNKNOWN_CHANNEL'],
            } + [2 => true];
        } catch (ConnectionException) {
            [$ok, $reason, $retry] = NotifyFailure::unreachable($row->channel === 'inbox' ? '消息中心' : '短信服务');
        } catch (Throwable $e) {
            [$ok, $reason] = [false, mb_substr($e->getMessage(), 0, 200)];
        }
        if ($ok === true) {
            DB::table('pt_notify_outbox')->where('id', $row->id)->update(['status' => 'SENT', 'sent_at' => now(), 'tries' => $row->tries + 1, 'error' => null, 'updated_at' => now()]);

            return 'sent';
        }
        if ($ok === null) {
            DB::table('pt_notify_outbox')->where('id', $row->id)->update(['status' => 'NOT_SENT', 'reason' => mb_substr((string) $reason, 0, 64), 'updated_at' => now()]);

            return 'not_sent';
        }
        $tries = (int) $row->tries + 1;
        $final = ! $retry || $tries >= (int) config($row->channel === 'inbox' ? 'partner.notify.inbox_max_tries' : 'partner.notify.max_tries', 3);
        $steps = (array) config('partner.notify.retry_minutes', [1, 5, 15, 60, 180]);
        DB::table('pt_notify_outbox')->where('id', $row->id)->update([
            'status' => $final ? 'FAILED' : 'PENDING',
            'tries' => $tries,
            'error' => mb_substr((string) $reason, 0, 500),
            'next_at' => now()->addMinutes((int) $steps[min($tries, count($steps)) - 1]),
            'updated_at' => now(),
        ]);
        if ($final) {
            Log::error('partner.notify_failed', ['id' => $row->id, 'event' => $row->event, 'channel' => $row->channel, 'error' => $reason]);
        }

        return 'failed';
    }

    /** @return array{0: ?bool, 1: ?string, 2?: bool} [true=已发, null=不发（原因）, false=失败（原因）；第三项 = 失败后还要不要再试] */
    private function sendInbox(object $row): array
    {
        $url = (string) config('partner.notify.inbox_url');
        if ($url === '') {
            return [null, 'NOT_CONFIGURED'];
        }
        [$title, $content] = NotifyDefaults::complete($row);
        $res = $this->http()->post($url, [
            'company_id' => (int) $row->company_id,
            'user_id' => (int) $row->user_id,
            'title' => $title,
            'content' => $content,
            'link' => NotifyDefaults::link($row->link),
            // 写进收件箱后应答丢了也会重试，收件箱按这个编号去重。带上创建时间：清空演示数据后编号会从头再来
            'idempotency_key' => 'partner-notify:'.$row->id.':'.strtotime((string) $row->created_at),
        ]);

        return $res->successful() ? [true, null] : NotifyFailure::fromResponse('消息中心', $res);
    }

    private function sendSms(object $row): array
    {
        $url = (string) config('partner.notify.sms_url');
        if ($url === '') {
            return [null, 'NOT_CONFIGURED'];
        }
        $vars = json_decode((string) $row->vars, true) ?: [];
        $body = ['user_id' => (int) $row->user_id, 'template' => (string) $row->sms_template, 'vars' => array_filter($vars, 'is_scalar')];
        // 用户主动发起的（邀约等）由调用方在 vars 里带 bill_company_id，计发起方 sms（12 §3.9）；平台系统通知不带
        if (! empty($vars['bill_company_id'])) {
            $body['bill_company_id'] = (int) $vars['bill_company_id'];
        }
        $res = $this->http()->post($url, $body);
        if (! $res->successful()) {
            return NotifyFailure::fromResponse('短信服务', $res);
        }
        $data = $res->json('data') ?? $res->json();
        if (is_array($data) && array_key_exists('sent', $data) && ! $data['sent']) {
            return [null, (string) ($data['reason'] ?? 'NOT_SENT')];
        }

        return [true, null];
    }

    private function sendEmail(object $row): array
    {
        if ((string) $row->email === '') {
            return [null, 'NO_EMAIL'];
        }
        app(MailSettings::class)->apply(); // 上线准备（product/32 C1）：页面上填的发信邮箱优先
        if (config('mail.default') !== 'smtp' || (string) config('mail.mailers.smtp.host') === '') {
            Log::info('partner.mail_not_configured', ['id' => $row->id, 'event' => $row->event]);

            return [null, 'NOT_CONFIGURED'];
        }
        Mail::raw((string) ($row->content ?? ''), function ($m) use ($row) {
            $m->to((string) $row->email)->subject((string) $row->title);
            $from = (string) config('partner.notify.mail_from');
            if ($from !== '') {
                $m->from($from);
            }
        });

        return [true, null];
    }

    private function http(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout((int) config('partner.notify.timeout', 5))->acceptJson()->withHeaders([
            'X-Internal-Service-Token' => (string) config('partner.notify.internal_service_token'),
            'X-Service-Name' => 'partner-service',
        ]);
    }
}
