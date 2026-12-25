<?php

namespace App\Billing\Release;

use App\Billing\Catalog;
use App\Billing\Jdy2Notify;
use Illuminate\Support\Facades\DB;

/**
 * 提醒（契约 67 §11）。同一件事同一档只记一条（dedupe_key 唯一），重复跑不重发；漏跑一天，下次补最近的那一档。
 * 手机号不入库。短信模板没报备前只记「没发」，不假装发过。
 */
class ReleaseNotices
{
    private const MAX_TRIES = 3;

    public function __construct(
        private readonly ReleaseRules $rules,
        private readonly ReleaseCases $cases,
        private readonly Catalog $catalog,
        private readonly ReleaseGates $gates,
    ) {}

    /** 该发的先记下来，再发 @return array{queued: int, sent: int, failed: int} */
    public function run(?int $only = null): array
    {
        $rule = $this->rules->active();
        if ($rule === null) {
            return ['queued' => 0, 'sent' => 0, 'failed' => 0];
        }
        $queued = $this->upcoming($rule->config, $only) + $this->active($rule->config, $only) + $this->exportMore($only);

        return ['queued' => $queued] + $this->deliver($only);
    }

    /** @param array<string, mixed> $cfg */
    private function upcoming(array $cfg, ?int $only): int
    {
        $n = 0;
        $marks = $cfg['plan.remind_before'];
        $subs = DB::table('subscriptions')->whereNotNull('expires_at')->where('expires_at', '>', now())->where('expires_at', '<=', now()->addDays($marks[0] + 1))
            ->when($only, static fn ($q) => $q->where('company_id', $only))->get();
        foreach ($subs as $s) {
            if (! $this->cases->inScope($s)) {
                continue;
            }
            $day = Day::of($s->expires_at);
            $left = Day::until($day);
            $mark = self::mark($marks, $left);
            if ($mark !== null) {
                $n += $this->queue(0, (int) $s->company_id, 'UPCOMING', $mark, $day, '套餐还有 '.$left.' 天到期',
                    $this->edition($s->edition_code).'到 '.$day.' 到期。到期后有 '.$cfg['plan.buffer_days'].' 天缓冲，过后会停用并进入数据清除倒计时。请及时续费或导出数据。');
            }
        }

        return $n;
    }

    /** @param array<string, mixed> $cfg */
    private function active(array $cfg, ?int $only): int
    {
        $n = 0;
        foreach (DB::table('rel_cases')->where('scope', 'COMPANY')->whereIn('status', ReleaseCases::ACTIVE)->when($only, static fn ($q) => $q->where('company_id', $only))->get() as $c) {
            $id = (int) $c->id;
            $cid = (int) $c->company_id;
            [, $day] = ReleaseCases::next($c);
            $left = Day::until($day);
            if ($c->paused_at !== null) {
                continue;
            }
            if ($c->status === 'BUFFER') {
                $n += $this->queue($id, $cid, 'EXPIRED', 0, substr((string) $c->expired_on, 0, 10), '套餐已到期',
                    $this->edition($c->edition_from).'已到期，现在按免费版使用。最后能用到 '.$day.'，之后停用。请续费或导出数据。');
                if ($left >= 0) {
                    $since = -Day::until((string) $c->expired_on);
                    $every = (int) $cfg['notice.buffer_every_days'];
                    $daily = $left < (int) $cfg['notice.buffer_daily_last'];
                    if ($daily || $since >= $every) {
                        // 最后几天每天一条；之前每隔几天一条
                        $mark = $daily ? $left : 1000 + intdiv($since, $every);
                        $n += $this->queue($id, $cid, 'BUFFER', $mark, $day, $left === 0 ? '明天停用' : '还有 '.$left.' 天停用',
                            '套餐已到期，最后能用到 '.$day.'，之后停用并进入数据清除倒计时。请续费或导出数据。');
                    }
                }
            } elseif (Switches::freeze()) {
                $frozen = Day::of((string) $c->frozen_at);
                $n += $this->queue($id, $cid, 'FROZEN', 0, $frozen, '服务已停用', '数据还在，最少保留到 '.$day.'。这之前续费，马上恢复原样；过后数据可能被清除，找不回来。');
                $mark = self::mark($cfg['notice.purge_before'], $left);
                if ($mark !== null && $left >= 0) {
                    $n += $this->queue($id, $cid, 'PURGE', $mark, $day, '数据最少再保留 '.$left.' 天', '数据保留到 '.$day.'，过后可能被清除，清除后找不回来。需要的话请尽快续费。');
                }
            }
        }

        return $n;
    }

    /**
     * 导出内容补齐了：记下日期（清除要从这天起再等 30 天），给以前导出过、现在还在流程里的每一家提醒一次，请他们重新导出。
     * 日期只记第一次，不会往后改；哪天又不齐了就抹掉，再齐时重新算。
     */
    private function exportMore(?int $only): int
    {
        $row = DB::table('rel_runtime')->where('id', 1);
        if (! $this->gates->exportFull()) {
            (clone $row)->whereNotNull('export_full_at')->update(['export_full_at' => null]);

            return 0;
        }
        (clone $row)->whereNull('export_full_at')->update(['export_full_at' => now()]);
        $full = (clone $row)->value('export_full_at');
        $n = 0;
        foreach (DB::table('rel_cases')->where('scope', 'COMPANY')->whereIn('status', ReleaseCases::ACTIVE)->when($only, static fn ($q) => $q->where('company_id', $only))->get() as $c) {
            if (DB::table('rel_exports')->where('company_id', $c->company_id)->where('created_at', '<', $full)->whereIn('status', ['READY', 'EXPIRED'])->exists()) {
                $n += $this->queue((int) $c->id, (int) $c->company_id, 'EXPORT_MORE', 0, Day::of($full), '整包导出能带走的更多了，请重新导出一次',
                    '你们以前导出的包里没有官网、地图、AI 报告和资料、公众号文章、AI 写程序做的系统、看板、流程设计、二维码、数据流结果表，现在都能导出了。请到费用中心重新导出一次，这一次不占次数。');
            }
        }

        return $n;
    }

    /** 最近一档：剩 6 天而档位是 7、3、1，就是 7；还没到最早一档 = null */
    public static function mark(array $marks, int $left): ?int
    {
        $hit = array_filter($marks, static fn (int $m): bool => $m >= $left);

        return $hit === [] || $left < 0 ? null : min($hit);
    }

    /** 日期写进去重键：截止日往后推了，按新的日期重新提醒 */
    private function queue(int $caseId, int $cid, string $kind, int $mark, string $day, string $title, string $content): int
    {
        $n = 0;
        foreach (['INBOX', 'SMS'] as $channel) {
            $n += DB::table('rel_notices')->insertOrIgnore([
                'case_id' => $caseId, 'company_id' => $cid, 'dedupe_key' => implode(':', [$kind, $cid, $caseId, $day, $mark, $channel]),
                'kind' => $kind, 'day_mark' => $mark, 'channel' => $channel, 'title' => $title, 'content' => $content, 'content_hash' => hash('sha256', $title.'|'.$content),
                'status' => $channel === 'SMS' ? 'SKIPPED' : 'PENDING',
                // 发短信的部分等模板报备好再接（二期）；在那之前如实记「没发」
                'error' => $channel === 'SMS' ? 'SMS_NOT_READY' : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $n;
    }

    /** @return array{sent: int, failed: int} */
    private function deliver(?int $only): array
    {
        $r = ['sent' => 0, 'failed' => 0];
        $rows = DB::table('rel_notices')->where('channel', 'INBOX')->whereIn('status', ['PENDING', 'FAILED'])->where('tries', '<', self::MAX_TRIES)
            ->where('created_at', '>=', now()->subDays(3))->when($only, static fn ($q) => $q->where('company_id', $only))->orderBy('id')->limit(500)->get();
        foreach ($rows as $n) {
            $ok = Jdy2Notify::send((int) $n->company_id, [], true, $n->title, $n->content, '/plan-center', 'release:'.$n->dedupe_key, '到期与数据释放', 'important');
            DB::table('rel_notices')->where('id', $n->id)->update([
                'status' => $ok ? 'SENT' : 'FAILED', 'tries' => $n->tries + 1, 'error' => $ok ? null : 'INBOX_FAILED', 'sent_at' => $ok ? now() : null, 'updated_at' => now(),
            ]);
            $r[$ok ? 'sent' : 'failed']++;
        }

        return $r;
    }

    /** 平台人员登记：打过电话了 */
    public function phone(object $c, int $operator, bool $reached, string $note): void
    {
        $this->reach($c, 'PHONE', $operator, $reached, $note, 'PHONE:'.$c->id.':'.$operator.':'.bin2hex(random_bytes(6)));
        Events::add((int) $c->id, 'PHONE_NOTICE', $c->status, $c->status, ['reached' => $reached, 'note' => $note], 'user:'.$operator);
    }

    /** 停用后，企业超级管理员打开过页面：算知道了。每天最多记一条 */
    public function seen(object $c, int $userId): void
    {
        $this->reach($c, 'PAGE', $userId, true, '超级管理员打开了停用说明', 'PAGE:'.$c->id.':'.$userId.':'.Day::today());
    }

    private function reach(object $c, string $channel, int $user, bool $ok, string $note, string $key): void
    {
        DB::table('rel_notices')->insertOrIgnore([
            'case_id' => $c->id, 'company_id' => $c->company_id, 'dedupe_key' => $key, 'kind' => $channel === 'PHONE' ? 'PHONE' : 'ACK', 'channel' => $channel,
            'user_id' => $user, 'title' => $channel === 'PHONE' ? '电话通知' : '页面已看到', 'content' => mb_substr($note, 0, 1000), 'content_hash' => hash('sha256', $note),
            'status' => $ok ? 'REACHED' : 'FAILED', 'tries' => 1, 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function edition(?string $code): string
    {
        return (string) ($this->catalog->edition((string) $code)?->name ?? '套餐');
    }
}
