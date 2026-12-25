<?php

namespace App\Site\Leads;

use App\Site\Content\PlatformClient;
use App\Site\Models\Site;
use App\Site\Support\SiteException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * 官网留言（H6 / H8 / 27 §9）：限流 + 蜂罐 + 最短填写时间 + 每站每日上限 + 同 IP 同内容去重，然后写进企业指定的表单
 * （forms-service 现有 POST /api/v1/forms/instances，创建人 = 站点 owner_user_id）。
 * 表单一时写不进（5xx / 连不上）：加密暂存 site_leads_log.payload_enc，5 分钟任务补写（retryPending）。
 * 表单拒收（422，例如表单被删、字段改了）：访客当场看到「没提交成功，请直接电话联系」，加密正文留着（status=failed），
 * 官网概览「没送达的留言」卡片里能看、能手动重新投递（undelivered / retryOne / dismiss，G4 2026-12-19）。
 * 日志只存 IP 和内容的哈希，不存留言原文（加密正文写成功、或管理员标记已处理时清空）。
 */
class LeadService
{
    /** 访客提交时最多等表单服务几秒；超过就先回「提交成功」，留言已加密存下，由 5 分钟任务补写 */
    private const SYNC_SECONDS = 4.0;

    public const FIELDS = ['name' => 50, 'phone' => 30, 'company' => 100, 'email' => 100, 'need' => 500, 'message' => 1000, 'address' => 100];

    /** 留言字段的中文名（「没送达的留言」卡片里显示用；和主题 lead_form/_form.blade.php 的默认标签一致） */
    public const LABELS = ['name' => '姓名', 'phone' => '电话', 'company' => '公司名称', 'email' => '邮箱', 'need' => '需要的服务', 'message' => '需求描述', 'address' => '地址', 'source' => '来源'];

    /** 写不进表单时给访客的话（公开接口 424 SITE_LEAD_NOT_DELIVERED） */
    public const NOT_DELIVERED_MESSAGE = '提交没成功，请直接电话联系我们';

    public function __construct(private readonly PlatformClient $platform) {}

    /**
     * @param  array<string, mixed>  $input  {page, section, fields:{…}, hp, t}
     * @return array{status: string}  ok / pending / spam
     */
    public function submit(Site $site, array $input, string $ip): array
    {
        if (! (bool) config('site.public_form_enabled', true)) {
            throw new SiteException(503, 'SITE_LEAD_DISABLED', '留言功能暂时关闭');
        }
        if (! $site->isLive()) {
            throw new SiteException(404, 'NOT_FOUND', '站点不存在');
        }
        $config = $this->liveConfig($site);
        $lead = $config['lead_form'] ?? null;
        if (! is_array($lead)) {
            throw new SiteException(404, 'SITE_LEAD_NOT_BOUND', '这个网站没有开放留言');
        }
        $ipHash = hash_hmac('sha256', $ip, (string) config('app.key'));

        // 限流：每 IP 每分钟、每天
        $minuteKey = 'site-lead-m:'.$ipHash;
        $dayKey = 'site-lead-d:'.$ipHash.':'.now()->format('Ymd');
        if (RateLimiter::tooManyAttempts($minuteKey, (int) config('site.lead_rate_per_minute', 3))
            || RateLimiter::tooManyAttempts($dayKey, (int) config('site.lead_rate_per_day', 20))) {
            $this->log($site, 'limited', 'ip_rate', $ipHash, null);
            throw new SiteException(429, 'TOO_MANY_REQUESTS', '提交太频繁，请稍后再试');
        }
        $hit = static function () use ($minuteKey, $dayKey): void {
            RateLimiter::hit($minuteKey, 60);
            RateLimiter::hit($dayKey, 86400);
        };

        // 蜂罐 / 太快：假装成功
        $hp = $input['hp'] ?? ($input['website'] ?? '');   // S2 表单的蜂罐字段叫 website
        $t = $input['t'] ?? null;
        if ((is_string($hp) && trim($hp) !== '') || ! is_string($hp) || (is_numeric($t) && (float) $t < (float) config('site.lead_min_seconds', 2))) {
            $hit();
            $this->log($site, 'spam', is_numeric($t) && (float) $t < (float) config('site.lead_min_seconds', 2) ? 'too_fast' : 'honeypot', $ipHash, null);

            return ['status' => 'ok'];
        }

        // 字段
        $raw = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        $fields = [];
        $errors = [];
        foreach ($raw as $k => $v) {
            if (! is_string($k) || ! isset(self::FIELDS[$k])) {
                continue;   // 不认识的字段直接丢
            }
            if ($v === null) {
                continue;   // 没填的项：浏览器表单提交的空串被框架转成了 null（G4：以前这里报「格式不对」，留空就交不上）
            }
            if (! is_scalar($v)) {
                $errors[] = ['path' => 'fields.'.$k, 'code' => 'invalid', 'message' => '格式不对'];

                continue;
            }
            $v = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $v));
            if (! mb_check_encoding($v, 'UTF-8')) {
                $errors[] = ['path' => 'fields.'.$k, 'code' => 'invalid', 'message' => '格式不对'];

                continue;
            }
            if ($v === '') {
                continue;
            }
            if (mb_strlen($v) > self::FIELDS[$k]) {
                $errors[] = ['path' => 'fields.'.$k, 'code' => 'too_long', 'message' => '太长了'];

                continue;
            }
            if ($k === 'phone' && preg_match('/^[0-9+\-() ]{5,30}$/', $v) !== 1) {
                $errors[] = ['path' => 'fields.phone', 'code' => 'bad_phone', 'message' => '电话号码格式不对'];

                continue;
            }
            if ($k === 'email' && filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = ['path' => 'fields.email', 'code' => 'bad_email', 'message' => '邮箱格式不对'];

                continue;
            }
            $fields[$k] = $v;
        }
        if ($errors !== []) {
            throw SiteException::invalid($errors, '留言内容有误');
        }
        if (! isset($fields['phone']) && ! isset($fields['email']) && ! isset($fields['name'])) {
            throw SiteException::invalid([['path' => 'fields.phone', 'code' => 'required', 'message' => '请留下联系方式']], '请留下联系方式');
        }
        // 字段填错（上面两处 422）不占限流额度：访客改正后马上能再交；通过校验的才计数
        $hit();

        // 每站每日上限
        $limit = (int) ($lead['daily_limit'] ?? config('site.lead_daily_limit_default', 200));
        $today = DB::table('site_leads_log')->where('site_id', $site->id)->whereIn('status', ['ok', 'pending'])
            ->where('created_at', '>=', now()->startOfDay())->count();
        if ($today >= $limit) {
            $this->log($site, 'limited', 'site_daily', $ipHash, null);
            throw new SiteException(429, 'SITE_LEAD_DAILY_LIMIT', '今天的留言已满，请直接电话联系');
        }

        // 同 IP 同内容 1 小时去重
        ksort($fields);
        $contentHash = hash('sha256', $ipHash.json_encode($fields, JSON_UNESCAPED_UNICODE));
        $values = $this->values($lead, $fields);
        if ($values === []) {
            throw new SiteException(503, 'SITE_LEAD_NOT_BOUND', '留言表单字段没有设置好');
        }
        // 查重和入库要连着做：连点两下时后一次等前一次先落库，再认出是同一条
        try {
            $logId = Cache::lock('site-lead-once:'.$site->id.':'.$contentHash, 10)->block(3, function () use ($site, $ipHash, $contentHash, $values): int {
                $payload = Crypt::encryptString(json_encode($values, JSON_UNESCAPED_UNICODE));
                $old = DB::table('site_leads_log')->where('site_id', $site->id)->where('content_hash', $contentHash)
                    ->where('created_at', '>=', now()->subHour())
                    ->where(fn ($q) => $q->whereIn('status', ['ok', 'pending'])->orWhere(fn ($f) => $f->where('status', 'failed')->whereNotNull('payload_enc')))
                    ->orderByDesc('id')->first(['id', 'status', 'reason']);
                if ($old === null) {
                    return $this->log($site, 'pending', null, $ipHash, $contentHash, $payload);
                }
                if ($old->status !== 'failed' || $old->reason === 'SITE_LEAD_UNCERTAIN') {
                    return 0;   // 已经收下了；说不清写没写进去的等管理员核对，不自动再写
                }
                // 上次被表单拒收、访客又点了一次：接着用原来那条，不另存一条（updated_at 刷新，免得补写任务同时来投）
                DB::table('site_leads_log')->where('id', $old->id)->update(['status' => 'pending', 'payload_enc' => $payload, 'updated_at' => now()]);

                return (int) $old->id;
            });
        } catch (LockTimeoutException) {
            throw new SiteException(503, 'SITE_LEAD_UNAVAILABLE', '留言暂时提交不了，请稍后再试');
        }
        if ($logId === 0) {
            return ['status' => 'ok'];
        }
        $status = $this->deliver($site, $lead, $logId, $values, self::SYNC_SECONDS);
        if ($status === 'failed') {
            // 表单拒收：不能再让访客以为成功了。内容已加密留在 site_leads_log，管理员在概览里能看到并重新投递
            throw new SiteException(424, 'SITE_LEAD_NOT_DELIVERED', self::NOT_DELIVERED_MESSAGE);
        }

        return ['status' => $status];
    }

    /** 把暂存的留言补写进表单（5 分钟任务） */
    public function retryPending(int $limit = 100): array
    {
        $out = ['ok' => 0, 'failed' => 0, 'waiting' => 0];
        $rows = DB::table('site_leads_log')->where('status', 'pending')->where('updated_at', '<=', now()->subMinute())
            ->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            $site = Site::query()->find($row->site_id);
            $lead = $site !== null ? ($this->liveConfig($site)['lead_form'] ?? null) : null;
            try {
                $values = json_decode(Crypt::decryptString((string) $row->payload_enc), true);
            } catch (Throwable) {
                $values = null;
            }
            if ($site === null || ! is_array($lead) || ! is_array($values) || (int) $row->attempts >= 50) {
                // 放弃自动重试：解得开的内容留着，转进「没送达的留言」等管理员处理；站点没了 / 解不开的才清空
                $keep = $site !== null && is_array($values);
                DB::table('site_leads_log')->where('id', $row->id)->update(['status' => 'failed', 'reason' => 'gave_up', 'payload_enc' => $keep ? $row->payload_enc : null, 'updated_at' => now()]);
                if ($site !== null) {
                    LeadNotifier::failed($site, (int) $row->id, 'gave_up'); // jdy2-g7: notify
                }
                $out['failed']++;

                continue;
            }
            $s = $this->deliver($site, $lead, (int) $row->id, $values);
            $out[$s === 'ok' ? 'ok' : ($s === 'pending' ? 'waiting' : 'failed')]++;
        }

        return $out;
    }

    /** @return string ok / pending / failed */
    private function deliver(Site $site, array $lead, int $logId, array $values, ?float $seconds = null): string
    {
        $until = $seconds !== null ? microtime(true) + $seconds : null;
        $left = static fn (): ?float => $until !== null ? max(0.5, round($until - microtime(true), 2)) : null;
        $row = DB::table('site_leads_log')->where('id', $logId)->first(['status', 'content_hash', 'reason', 'attempts']);
        if (($row->status ?? null) === 'ok') {
            return 'ok';   // 别的进程刚写成
        }
        // 一条留言一个键：超时后补写、重新投递都带它，表单服务认得出是同一条
        $once = 'site-lead-'.$logId.'-'.substr((string) ($row->content_hash ?? ''), 0, 16);
        if (($row->reason ?? null) === 'SITE_LEAD_UNCERTAIN') {
            $once .= '-r'.(int) $row->attempts;   // 管理员核对过、确认要再投：换新键
        }
        try {
            $def = $this->platform->publishedDefinitionId((int) $site->company_id, (int) $site->owner_user_id, (int) $lead['system_id'], (int) $lead['column_id'], $seconds !== null ? $seconds / 2 : null);
            if ($def === null) {
                throw new SiteException(503, 'SITE_LEAD_UNAVAILABLE', '留言表单没发布或问不到');
            }
            try {
                $id = $this->platform->createInstance((int) $site->company_id, (int) $site->owner_user_id, (int) $lead['system_id'], $def, $values, $once, $left());
            } catch (SiteException $e) {
                // 访客留空的非必填项、或留言里本来就没有的字段，被表单要求必填：补占位文字再投一次（只补空的，不改访客填的）
                $fill = $e->status === 422 ? $this->blankFill($values, (array) ($e->data['fields'] ?? [])) : [];
                if ($fill === []) {
                    throw $e;
                }
                $id = $this->platform->createInstance((int) $site->company_id, (int) $site->owner_user_id, (int) $lead['system_id'], $def, $fill + $values, $once, $left());
            }
            $first = DB::table('site_leads_log')->where('id', $logId)->where('status', '<>', 'ok')->update(['status' => 'ok', 'payload_enc' => null, 'form_instance_id' => $id, 'reason' => null, 'updated_at' => now()]);
            if ($first > 0) {
                LeadNotifier::delivered($site, $lead, $logId); // jdy2-g7: notify
            }

            return 'ok';
        } catch (SiteException $e) {
            if ($e->status === 422) {
                // 加密正文不清空：留给「没送达的留言」卡片查看、重新投递
                DB::table('site_leads_log')->where('id', $logId)->where('status', '<>', 'ok')->update(['status' => 'failed', 'reason' => mb_substr($e->errorCode, 0, 200), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
                Log::warning('site.lead.rejected', ['site_id' => $site->id, 'code' => $e->errorCode]);
                LeadNotifier::failed($site, $logId, (string) $e->errorCode); // jdy2-g7: notify

                return 'failed';
            }
            DB::table('site_leads_log')->where('id', $logId)->where('status', '<>', 'ok')->update(['reason' => mb_substr($e->errorCode, 0, 200), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);

            return 'pending';
        }
    }

    /**
     * 「没送达的留言」：表单拒收的（failed）+ 还在自动重试的（pending），最新的在前。
     *
     * @return array{failed: int, pending: int, items: list<array<string, mixed>>}
     */
    public function undelivered(Site $site, int $limit = 50): array
    {
        $base = DB::table('site_leads_log')->where('site_id', $site->id)->whereNotNull('payload_enc');
        $failed = (clone $base)->where('status', 'failed')->count();
        $pending = (clone $base)->where('status', 'pending')->count();
        $labels = $this->fieldLabels($this->liveConfig($site)['lead_form'] ?? null);
        $items = [];
        foreach ((clone $base)->whereIn('status', ['failed', 'pending'])->orderByDesc('id')->limit(max(1, min(100, $limit)))->get() as $row) {
            try {
                $values = json_decode(Crypt::decryptString((string) $row->payload_enc), true);
            } catch (Throwable) {
                $values = null;
            }
            $fields = [];
            foreach (is_array($values) ? $values : [] as $fid => $v) {
                if (is_scalar($v) && (string) $v !== '') {
                    $fields[] = ['label' => $labels[(string) $fid] ?? (string) $fid, 'value' => mb_substr((string) $v, 0, 1000)];
                }
            }
            $items[] = [
                'id' => (int) $row->id,
                'status' => (string) $row->status,
                'reason' => self::reasonText((string) ($row->reason ?? ''), (string) $row->status),
                'attempts' => (int) $row->attempts,
                'readable' => is_array($values),
                'fields' => $fields,
                'created_at' => $row->created_at !== null ? \Illuminate\Support\Carbon::parse($row->created_at)->toIso8601String() : null,
                'updated_at' => $row->updated_at !== null ? \Illuminate\Support\Carbon::parse($row->updated_at)->toIso8601String() : null,
            ];
        }

        return ['failed' => $failed, 'pending' => $pending, 'items' => $items];
    }

    /**
     * 管理员手动重新投递一条没送达的留言（按站点现在线上版本绑定的表单）。
     *
     * @return array{status: string, reason: string}  ok / pending / failed
     */
    public function retryOne(Site $site, int $logId): array
    {
        $row = DB::table('site_leads_log')->where('id', $logId)->where('site_id', $site->id)
            ->whereIn('status', ['failed', 'pending'])->whereNotNull('payload_enc')->first();
        if ($row === null) {
            throw new SiteException(404, 'SITE_LEAD_NOT_FOUND', '这条留言已经处理过了，刷新看看');
        }
        $lead = $this->liveConfig($site)['lead_form'] ?? null;
        if (! is_array($lead)) {
            throw new SiteException(409, 'SITE_LEAD_NOT_BOUND', '网站还没有绑定接收留言的表单：先到「站点设置」绑定并发布，再重新投递');
        }
        try {
            $values = json_decode(Crypt::decryptString((string) $row->payload_enc), true);
        } catch (Throwable) {
            $values = null;
        }
        if (! is_array($values) || $values === []) {
            throw new SiteException(409, 'SITE_LEAD_UNREADABLE', '这条留言的内容读不出来了，无法重新投递');
        }
        $status = $this->deliver($site, $lead, (int) $row->id, $values);
        $now = DB::table('site_leads_log')->where('id', $row->id)->first(['status', 'reason']);

        return ['status' => $status, 'reason' => $status === 'ok' ? '' : self::reasonText((string) ($now->reason ?? ''), (string) ($now->status ?? 'failed'))];
    }

    /** 管理员已线下处理：清掉加密正文，不再出现在卡片里 */
    public function dismiss(Site $site, int $logId): void
    {
        $n = DB::table('site_leads_log')->where('id', $logId)->where('site_id', $site->id)->whereIn('status', ['failed', 'pending'])
            ->update(['status' => 'failed', 'reason' => 'dismissed', 'payload_enc' => null, 'updated_at' => now()]);
        if ($n === 0) {
            throw new SiteException(404, 'SITE_LEAD_NOT_FOUND', '这条留言已经处理过了，刷新看看');
        }
    }

    private static function reasonText(string $code, string $status): string
    {
        return match (true) {
            $code === 'SITE_LEAD_REJECTED' => '接收留言的表单拒收了（表单被删、字段改过，或有必填项留言里没有）。先检查表单，再点「重新投递」',
            $code === 'SITE_LEAD_UNCERTAIN' => '上次写表单时中途断了，可能已经写进去。先到表单里核对：有了就点「已处理」，没有再点「重新投递」',
            $code === 'gave_up' => '自动重试多次仍没写进表单，请检查接收留言的表单后重新投递',
            $code === 'SITE_LEAD_UNAVAILABLE' => $status === 'pending' ? '表单暂时写不进（没发布或服务忙），系统每 5 分钟自动重试' : '表单暂时写不进（没发布或服务忙）',
            $code === 'SITE_SOURCE_INVALID' => '接收留言的表单设置不完整，请到「站点设置」重新绑定',
            $status === 'pending' => '正在自动重试',
            default => '没写进表单'.($code !== '' ? '（'.mb_substr($code, 0, 60).'）' : ''),
        };
    }

    /** 表单字段 id → 中文名（按 lead_form.map 反查留言字段） @return array<string, string> */
    private function fieldLabels(mixed $lead): array
    {
        $out = [];
        foreach ((array) (is_array($lead) ? ($lead['map'] ?? []) : []) as $k => $fid) {
            if (is_string($k) && is_string($fid) && isset(self::LABELS[$k])) {
                $out[$fid] = self::LABELS[$k];
            }
        }

        return $out;
    }

    /** 表单点名的字段里，留言没填的 → 占位文字 @param list<mixed> $fields @return array<string, string> */
    private function blankFill(array $values, array $fields): array
    {
        $fill = [];
        foreach ($fields as $f) {
            if (is_string($f) && $f !== '' && trim((string) ($values[$f] ?? '')) === '') {
                $fill[$f] = '（访客未填写）';
            }
        }

        return $fill;
    }

    /** 留言字段 → 表单字段 id（lead_form.map），来源字段写 source_value（缺省「官网」） */
    private function values(array $lead, array $fields): array
    {
        $map = (array) ($lead['map'] ?? []);
        $values = [];
        $extra = [];
        foreach ($fields as $k => $v) {
            if (isset($map[$k]) && is_string($map[$k])) {
                $values[$map[$k]] = $v;
            } else {
                $extra[] = (self::LABELS[$k] ?? $k).'：'.$v;   // 区块里显示了、设置里没对应表单字段的（G4：以前直接丢）
            }
        }
        // 没对应字段的内容并进「需求描述」（没有就并进「需要的服务」），不让访客填的东西悄悄丢掉
        $into = null;
        foreach (['message', 'need'] as $k) {
            if (isset($map[$k]) && is_string($map[$k])) {
                $into = $map[$k];
                break;
            }
        }
        if ($extra !== [] && $into !== null) {
            $values[$into] = trim(($values[$into] ?? '')."\n".implode("\n", $extra));
        }
        if (isset($map['source']) && is_string($map['source'])) {
            $values[$map['source']] = (string) ($lead['source_value'] ?? '官网');
        }

        return $values;
    }

    /** 线上版本的配置（不是草稿：草稿里改了留言表单，没发布前不生效） */
    private function liveConfig(Site $site): array
    {
        $v = $site->published_version_id !== null ? DB::table('site_versions')->where('id', $site->published_version_id)->value('config') : null;
        $c = is_string($v) ? json_decode($v, true) : null;

        return is_array($c) ? $c : [];
    }

    private function log(Site $site, string $status, ?string $reason, string $ipHash, ?string $contentHash, ?string $payload = null): int
    {
        return (int) DB::table('site_leads_log')->insertGetId([
            'site_id' => $site->id,
            'company_id' => $site->company_id,
            'status' => $status,
            'reason' => $reason,
            'ip_hash' => $ipHash,
            'content_hash' => $contentHash,
            'payload_enc' => $payload,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
