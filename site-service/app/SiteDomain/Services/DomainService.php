<?php

namespace App\SiteDomain\Services;

use App\Site\Models\Site;
use App\Site\Render\SiteUrls;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteDomain\Cdn\CdnDriver;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Dns\DnsChecker;
use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Support\DomainName;
use App\SiteDomain\Support\Texts;
use App\Support\Billing\BillingClient;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** 企业端 / 平台端的操作。这里只改自己的库和查 DNS；动 CDN 的都交给后台（DomainEngine）。 */
class DomainService
{
    public function __construct(
        private readonly CdnSettings $settings,
        private readonly DomainEngine $engine,
        private readonly DnsChecker $dns,
        private readonly BillingClient $billing,
        private readonly OriginManifest $manifest,
        private readonly Rerender $rerender,
        private readonly CdnManager $cdn,
        private readonly Purger $purger,
    ) {}

    // ------------------------------------------------------------------ 企业端

    public function list(Site $site): array
    {
        $reason = $this->reason($site->company_id);
        $sim = $this->settings->simulated();

        return [
            'enabled' => $reason === null, 'reason' => $reason, 'reason_text' => $reason !== null ? Texts::REASON[$reason] : null,
            'simulated' => $sim, 'simulated_hint' => $sim ? '模拟环境：没有接真实 CDN，域名不会真的能访问' : null,
            'quota' => ['used' => $this->used($site->company_id), 'max' => $this->max($site->company_id)],
            'icp_required' => true, 'icp_review_required' => $this->settings->reviewRequired(), 'platform_url' => SiteUrls::publicUrl($site->slug),
            'items' => SiteDomain::query()->kept()->where('company_id', $site->company_id)->orderBy('id')->get()->map(fn (SiteDomain $d): array => $this->present($d))->all(),
        ];
    }

    private function reason(int $company): ?string
    {
        return match (true) {
            ! CdnSettings::switchOn() => 'switch_off',
            ! $this->settings->enabled() => 'platform_off',
            $this->settings->missing() !== [] => 'not_configured',
            ! $this->planHasWebsite($company) => 'feature_not_in_plan',
            $this->max($company) === 0 => 'quota_zero',
            default => null,
        };
    }

    /** 问不到计费 = 放行（和现有口径一致） */
    public function planHasWebsite(int $company): bool
    {
        $s = $this->billing->entitlements($company);

        return $s === null || BillingClient::unrestricted($s) || (int) ($s['features']['f_website'] ?? 1) === 1;
    }

    private function max(int $company): int
    {
        return $this->settings->limitFor((string) ($this->billing->entitlements($company)['edition'] ?? ''), $company);
    }

    private function used(int $company): int
    {
        return SiteDomain::query()->kept()->where('company_id', $company)->where('status', '<>', 'removing')->count();
    }

    public function add(Site $site, array $in, SiteActor $actor): SiteDomain
    {
        if (($r = $this->reason($site->company_id)) !== null) {
            throw new SiteException(409, 'DOMAIN_FEATURE_OFF', Texts::REASON[$r], ['reason' => $r]);
        }
        $demo = $this->settings->simulated() && (bool) config('site_domain.simulate_dns');
        $n = DomainName::parse($in['domain'] ?? null, fn (string $a): ?string => $this->settings->platformProblem($a, (int) $site->company_id), $demo);
        $icp = DomainName::icp($in['icp'] ?? null) ?? throw new SiteException(422, 'DOMAIN_ICP_INVALID', '请填写这个域名的备案号，例如 津ICP备00000000号-1');
        if (($in['icp_declared'] ?? null) !== true) {
            throw new SiteException(422, 'DOMAIN_ICP_DECLARE_REQUIRED', '请先确认已在接入商办好接入备案');
        }
        DomainName::under($n->ascii, [CdnSettings::zone()]) && app(PlatformSite::class)->assertSite($site);
        $key = 'sitedom:add:'.$site->company_id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw new SiteException(429, 'DOMAIN_TOO_FREQUENT', '添加太频繁，请一小时后再试', ['retry_after' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 3600);
        // 同一企业的添加排队，免得并发绕过数量限制
        // 键名不能和上面的限次计数一样：文件 / redis 缓存里两者是同一个格子
        $lock = Cache::lock('sitedom:addlock:'.$site->company_id, 30);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw new SiteException(429, 'DOMAIN_TOO_FREQUENT', '正在处理上一次添加，请稍后再试', ['retry_after' => 5]);
        }
        try {
            $live = $site->company_id.':'.$n->ascii;
            if (SiteDomain::query()->where('live_key', $live)->exists()) {
                throw new SiteException(409, 'DOMAIN_EXISTS', '这个域名已经加过了');
            }
            if (SiteDomain::query()->where('claim_key', $n->ascii)->exists()) {
                throw new SiteException(409, 'DOMAIN_TAKEN', '这个域名已被其他企业绑定');
            }
            $used = $this->used($site->company_id);
            $max = $this->max($site->company_id);
            if ($used >= $max) {
                throw new SiteException(409, 'DOMAIN_QUOTA_EXCEEDED', '当前套餐最多绑定 '.$max.' 个域名', ['used' => $used, 'max' => $max]);
            }
            try {
                $d = SiteDomain::query()->create(['company_id' => $site->company_id, 'site_id' => $site->id, 'domain' => $n->ascii, 'display' => $n->display, 'zone' => $n->zone, 'live_key' => $live,
                    'status' => 'pending_txt', 'driver' => $this->settings->driver(), 'txt_token' => bin2hex(random_bytes(16)), 'icp' => $icp, 'icp_declared_at' => now(), 'icp_declared_by' => $actor->userId,
                    'icp_review' => $this->settings->reviewRequired() ? 'pending' : 'not_required', 'next_run_at' => now()->addMinute(), 'created_by' => $actor->userId]);
            } catch (UniqueConstraintViolationException) {
                throw new SiteException(409, 'DOMAIN_EXISTS', '这个域名已经加过了');
            }
        } finally {
            $lock->release();
        }
        // 趁还没改解析，记下它现在指向哪：向导里提醒「改了以后原来的网站会打不开」
        $d->update(['dns_seen' => ['before' => ['ok' => null, 'seen' => $this->dns->now($d), 'at' => now()->toIso8601String()]]]);   // 不算「检查过」，不写 checked_at
        $this->log($d, 'domain.add', '添加域名，备案号 '.$icp, $actor, $site);

        return $d->refresh();
    }

    public function find(int $id, ?int $company): SiteDomain
    {
        $q = SiteDomain::query()->kept()->whereKey($id);
        if ($company !== null) {
            $q->where('company_id', $company);
        }

        return $q->first() ?? throw new SiteException(404, 'DOMAIN_NOT_FOUND', '没有这个域名');
    }

    public function check(SiteDomain $d): SiteDomain
    {
        if ($d->status === 'suspended') {
            throw new SiteException(409, 'DOMAIN_SUSPENDED', '这个域名已暂停，不能检测');
        }
        $key = 'sitedom:check:'.$d->id;
        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw new SiteException(429, 'DOMAIN_CHECK_LIMIT', '检测太频繁，请稍后再试', ['retry_after' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
        $this->look($d);

        return $d->refresh();
    }

    /** 只查 DNS 并让后台马上接着做；不直接动 CDN，也不累计失效天数 */
    private function look(SiteDomain $d): void
    {
        if ($d->status === 'removing') {
            return;
        }
        if ($d->status === 'failed') {
            if (! $d->error_retryable) {
                return;
            }
            $this->engine->restart($d);
        }
        $this->engine->seen($d, 'txt', $this->dns->txt($d));
        if ($d->cname_target !== null) {
            $this->engine->seen($d, 'cname', $this->dns->cname($d));
        }
        $d->refresh();
        if ($d->status === 'active') {
            if (($d->dns_seen['txt']['ok'] ?? null) === true && ($d->dns_seen['cname']['ok'] ?? null) === true && $d->dns_fail_days > 0) {
                $d->update(['dns_fail_days' => 0, 'error_code' => null]);
            }

            return;
        }
        // 正在按 CDN 的限流要求等待的不提前
        if (! in_array($d->error_code, ['CDN_RATE_LIMITED', 'CDN_KEY_INVALID'], true)) {
            SiteDomain::query()->whereKey($d->id)->where('status', $d->status)->update(['next_run_at' => now()]);
        }
    }

    public function primary(SiteDomain $d, SiteActor $actor, Site $site): void
    {
        DB::transaction(function () use ($d): void {
            SiteDomain::query()->where('site_id', $d->site_id)->lockForUpdate()->get(['id']);
            if (SiteDomain::query()->whereKey($d->id)->value('status') !== 'active') {
                throw new SiteException(409, 'DOMAIN_NOT_ACTIVE', '域名生效后才能设为主域名');
            }
            SiteDomain::query()->where('site_id', $d->site_id)->whereKeyNot($d->id)->update(['is_primary' => false]);
            SiteDomain::query()->whereKey($d->id)->update(['is_primary' => true]);
        });
        $this->log($d, 'domain.primary', '设为主域名', $actor, $site);
        $this->rerender->request($d->site_id);
        $this->manifest->write();
    }

    /** @return array{id: int, status: string} */
    public function remove(int $id, ?int $company, SiteActor $actor): array
    {
        $q = SiteDomain::query()->whereKey($id);
        if ($company !== null) {
            $q->where('company_id', $company);
        }
        $d = $q->first() ?? throw new SiteException(404, 'DOMAIN_NOT_FOUND', '没有这个域名');
        if (in_array($d->status, ['removed', 'removing'], true)) {
            return ['id' => $d->id, 'status' => $d->status];
        }
        // 后台可能正在建 CDN：先改成 removing，它会自己停下来；清理由后台按登记的资源做
        $touched = DB::table('site_cdn_resources')->where('domain_id', $d->id)->exists() || $d->status === 'cdn_creating';
        $attrs = ['remove_reason' => $company !== null ? 'user' : 'platform', 'remove_requested_at' => now(), 'attempts' => 0, 'next_run_at' => $touched ? now() : null, 'is_primary' => false];
        try {
            $touched ? $this->engine->to($d, 'removing', $attrs, '申请解绑') : $this->engine->to($d, 'removed', $attrs + ['claim_key' => null, 'live_key' => null], '已解绑（没有接入过 CDN）');
        } catch (StaleState) {
            throw new SiteException(409, 'DOMAIN_STATE', '域名状态刚刚变了，请刷新后再试');
        }
        $this->log($d, 'domain.remove', '解绑域名', $actor, Site::query()->find($d->site_id));
        $this->afterOff($d);

        return ['id' => $d->id, 'status' => $d->status];
    }

    /** 域名不再对外：马上从官网机清单里拿掉；主域名没了就换下一个 */
    private function afterOff(SiteDomain $d): void
    {
        if (! SiteDomain::query()->where(['site_id' => $d->site_id, 'status' => 'active', 'is_primary' => true])->exists()) {
            $next = SiteDomain::query()->where(['site_id' => $d->site_id, 'status' => 'active'])->orderBy('activated_at')->value('id');
            $next !== null && SiteDomain::query()->whereKey($next)->update(['is_primary' => true]);
        }
        if ($d->activated_at !== null) {
            $this->rerender->request($d->site_id);
        }
        $this->manifest->write();
    }

    // ------------------------------------------------------------------ 平台端

    public function approve(SiteDomain $d, bool $ok, string $note, SiteActor $actor): SiteDomain
    {
        if (! in_array($d->status, ['pending_txt', 'verified'], true)) {
            throw new SiteException(409, 'DOMAIN_STATE', '只有还没接入 CDN 的域名才能确认备案；已接入的请用「停用」');
        }
        if (! $ok && $note === '') {
            throw new SiteException(422, 'DOMAIN_NOTE_REQUIRED', '请填写不通过的原因，客户能看到');
        }
        $n = SiteDomain::query()->whereKey($d->id)->whereIn('status', ['pending_txt', 'verified'])->update(['icp_review' => $ok ? 'approved' : 'rejected', 'icp_review_note' => $note !== '' ? $note : null,
            'icp_reviewed_by' => $actor->userId, 'icp_reviewed_at' => now(), 'next_run_at' => now()]);
        if ($n !== 1) {
            throw new SiteException(409, 'DOMAIN_STATE', '域名状态刚刚变了，请刷新后再试');
        }
        $this->log($d->refresh(), $ok ? 'domain.icp_approve' : 'domain.icp_reject', ($ok ? '平台人工确认备案号' : '备案号未通过').($note !== '' ? '：'.$note : ''), $actor, Site::query()->find($d->site_id));

        return $d;
    }

    public function suspend(SiteDomain $d, string $by, string $reason, SiteActor $actor): SiteDomain
    {
        if (in_array($d->status, ['suspended', 'removing', 'removed'], true)) {
            throw new SiteException(409, 'DOMAIN_STATE', '这个状态不能停用');
        }
        $was = $d->activated_at !== null && $d->status === 'active';
        try {
            $this->engine->to($d, 'suspended', ['prev_status' => $d->status, 'suspended_by' => $by, 'suspend_reason' => $reason !== '' ? $reason : null, 'is_primary' => false, 'attempts' => 0, 'next_run_at' => now()], '停用'.($reason !== '' ? '：'.$reason : ''));
        } catch (StaleState) {
            throw new SiteException(409, 'DOMAIN_STATE', '域名状态刚刚变了，请刷新后再试');
        }
        $this->log($d, 'domain.suspend', $by.($reason !== '' ? '：'.$reason : ''), $actor, Site::query()->find($d->site_id));
        $was && $by === 'platform' && $this->purger->domain($d, $this->engine->serverOf($d));   // 平台停用要马上看不到，不等下一分钟
        $this->afterOff($d);

        return $d->refresh();
    }

    public function resume(SiteDomain $d, SiteActor $actor): SiteDomain
    {
        if ($d->status !== 'suspended') {
            throw new SiteException(409, 'DOMAIN_STATE', '只有已停用的域名才能恢复');
        }
        // 验证过的从「已验证」重走一遍（证书还在，不用重新签）；没验证过的回到等 TXT
        try {
            $this->engine->to($d, $d->txt_verified_at !== null && $d->claim_key !== null ? 'verified' : 'pending_txt', ['prev_status' => null, 'suspended_by' => null, 'suspend_reason' => null, 'attempts' => 0, 'next_run_at' => now()]
                + ($d->txt_verified_at === null ? ['created_at' => now()] : []), '恢复');
        } catch (StaleState) {
            throw new SiteException(409, 'DOMAIN_STATE', '域名状态刚刚变了，请刷新后再试');
        }
        $this->log($d, 'domain.resume', '恢复域名', $actor, Site::query()->find($d->site_id));

        return $d->refresh();
    }

    public function recheck(SiteDomain $d, SiteActor $actor): SiteDomain
    {
        if ($d->status === 'suspended') {
            throw new SiteException(409, 'DOMAIN_STATE', '已停用的域名请先恢复');
        }
        if (in_array($d->status, ['removing', 'active'], true) || $d->error_code !== null) {
            // 平台处理完问题后让它立刻再跑
            SiteDomain::query()->whereKey($d->id)->where('status', $d->status)->update(['next_run_at' => now(), 'attempts' => 0]);
        }
        $this->look($d);
        DomainEvent::log($d, 'domain.recheck', '平台手动复查', $actor);

        return $d->refresh();
    }

    /** 刚提交完再看一眼状态；看不到不要紧，定时任务会接着看 */
    private function whitelistState(CdnDriver $drv, SiteDomain $d): ?string
    {
        try {
            return $drv->whitelistFind($d->domain)['status'] ?? null;
        } catch (CdnError) {
            return null;
        }
    }

    public function whitelist(SiteDomain $d, SiteActor $actor): SiteDomain
    {
        if ($d->whitelist_submitted_at !== null) {
            throw new SiteException(409, 'DOMAIN_WHITELIST_SUBMITTED', '已经提交过白，同机房同域名只能提交一次');
        }
        $server = $this->engine->serverOf($d) ?? throw new SiteException(409, 'DOMAIN_STATE', '域名还没有接入 CDN，不能提交过白');
        $lock = Cache::lock('sitedom:wl:'.$d->id, 120);
        if (! $lock->get()) {
            throw new SiteException(409, 'DOMAIN_WHITELIST_SUBMITTED', '正在提交，请稍后刷新');
        }
        try {
            $drv = $this->cdn->driver($d->driver);
            $st = $drv->whitelistFind($d->domain)['status'] ?? null;
            if ($st === null) {
                $d->update(['whitelist_submitted_at' => now(), 'whitelist_status' => 'submitting']);
                try {
                    $drv->whitelistSubmit($server, $d->domain);
                    $st = $this->whitelistState($drv, $d) ?? 'submitted';
                } catch (CdnError $e) {
                    // 不确定成没成的保留「已提交」，不让再点
                    $e->uncertain || $d->update(['whitelist_submitted_at' => null, 'whitelist_status' => null]);
                    throw $e;
                }
            }
            $d->update(['whitelist_submitted_at' => $d->whitelist_submitted_at ?? now(), 'whitelist_status' => mb_substr($st, 0, 32)]);
        } catch (CdnError $e) {
            throw new SiteException(502, $e->errorCode, $e->getMessage());
        } finally {
            $lock->release();
        }
        $this->log($d, 'domain.whitelist', '提交域名过白', $actor, Site::query()->find($d->site_id));

        return $d->refresh();
    }

    private function log(SiteDomain $d, string $action, string $message, SiteActor $actor, ?Site $site): void
    {
        DomainEvent::log($d, $action, $message, $actor);
        SiteAudit::record($actor, $action, $site, ['domain' => $d->domain, 'domain_id' => $d->id], 'success', 2);
    }

    // ------------------------------------------------------------------ 展示

    /** 还没换到官网、现在又指着别的服务器：给一句提醒；其他情况 null */
    private function oldSite(SiteDomain $d, array $seen, bool $switched): ?array
    {
        $stage = $d->status === 'failed' ? $d->failed_step : $d->status;
        if (! in_array($stage, ['pending_txt', 'verified', 'cdn_creating', 'pending_cname'], true) || $switched || ($seen['cname']['ok'] ?? null) === true) {
            return null;
        }
        $to = ($seen['cname']['seen'] ?? []) ?: ($seen['before']['seen'] ?? []);
        if ($to === []) {
            return null;
        }

        return ['points_to' => $to, 'message' => $d->display.' 现在指向别的服务器（'.implode('、', array_slice($to, 0, 3)).'）。改解析以后，原来那里的网站会打不开；要是还在用，请先别改。'];
    }

    public function present(SiteDomain $d, bool $admin = false): array
    {
        $seen = $d->dns_seen ?? [];
        // 有的公共 DNS 已经是新的、有的还是旧的：客户已经改对了，别再叫 TA 改
        $spread = static fn (string $k, ?string $v): bool => ($seen[$k]['ok'] ?? null) === false && $v !== null && in_array($k === 'cname' ? strtolower(rtrim($v, '.')) : $v, (array) ($seen[$k]['seen'] ?? []), true);
        $live = $d->status === 'active' && $d->dns_fail_days === 0;   // 已生效、每日复查也没出过问题
        $rec = static fn (string $type, string $purpose, string $host, ?string $value, string $k, ?string $note): array => ['type' => $type, 'purpose' => $purpose, 'host' => $host, 'host_record' => $d->hostRecord($host),
            'zone' => $d->zone, 'value' => $value, 'ok' => $value !== null && ($live || $spread($k, $value)) ? true : ($seen[$k]['ok'] ?? null), 'seen' => $seen[$k]['seen'] ?? [],
            'note' => ! $live && $spread($k, $value) ? '已经改对了，正在各地生效，请稍等（一般十几分钟，最长一两天），不用再改' : $note];
        $err = null;
        if ($d->error_code !== null) {
            [$msg, $act] = Texts::error($d->error_code);
            $err = ['code' => $d->error_code, 'message' => $msg, 'retryable' => (bool) $d->error_retryable, 'action' => $act];
        }
        $left = $d->cert_expires_at !== null ? (int) floor(now()->diffInDays($d->cert_expires_at, false)) : null;
        $stage = $d->status === 'failed' ? $d->failed_step : ($d->status === 'suspended' ? $d->prev_status : $d->status);
        $limit = (int) config('site_domain.dns_unbind_days', 7);
        $out = [
            'id' => $d->id, 'domain' => $d->domain, 'display' => $d->display, 'is_apex' => $d->isApex(),
            'apex_hint' => $d->isApex() ? '这是根域名，只对它自己生效。腾讯云 DNSPod 可以给根域名加 CNAME：主机记录填 @，要先删掉 @ 原来的 A 记录；有邮箱（MX 记录）的域名不要加。别的服务商如果不让加，请改绑 www.'.$d->display : null,
            'old_site' => $this->oldSite($d, $seen, $spread('cname', $d->cname_target)),
            'status' => $d->status, 'status_text' => Texts::status($d),
            'step' => match ($stage) {
                'pending_txt' => 2, 'cert_issuing', 'active' => 4, default => 3
            },
            'simulated' => $d->simulated(),
            'records' => [
                $rec('TXT', 'verify', $d->txtHost(), $d->txtValue(), 'txt', '验证通过后也请保留，删掉会被自动解绑'),
                $rec('CNAME', 'access', $d->domain, $d->cname_target, 'cname', $d->cname_target === null ? '验证通过并接入 CDN 后生成' : null),
            ],
            'cert' => ['status' => $d->cert_status, 'expires_at' => $d->cert_expires_at?->toIso8601String(), 'days_left' => $left],
            'icp' => $d->icp, 'icp_review' => $d->icp_review, 'icp_review_note' => $d->icp_review_note,
            'is_primary' => $d->is_primary, 'can_set_primary' => $d->status === 'active' && ! $d->is_primary,
            'error' => $err,
            'dns_warning' => $d->status === 'active' && $d->dns_fail_days > 0 ? ['days' => $d->dns_fail_days, 'unbind_after_days' => $limit, 'message' => '解析已连续 '.$d->dns_fail_days.' 天没有通过检查，第 '.$limit.' 天会自动解绑'] : null,
            'expires_at' => $d->status === 'pending_txt' ? $d->created_at->addDays((int) config('site_domain.txt_ttl_days', 7))->toIso8601String() : null,
            'checked_at' => $d->checked_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String(), 'activated_at' => $d->activated_at?->toIso8601String(),
        ];
        if ($admin) {
            $err !== null && $d->error_message !== null && $out['error']['detail'] = $d->error_message;
            $out += ['company_id' => $d->company_id, 'site_id' => $d->site_id, 'site_slug' => $d->site?->slug, 'site_name' => (string) ($d->site?->settings['name'] ?? $d->site?->slug),
                'suspended_by' => $d->suspended_by, 'suspend_reason' => $d->suspend_reason, 'attempts' => $d->attempts, 'next_run_at' => $d->next_run_at?->toIso8601String(),
                'whitelist' => ['submitted_at' => $d->whitelist_submitted_at?->toIso8601String(), 'status' => $d->whitelist_status],
                'traffic_30d_bytes' => (int) DB::table('site_cdn_traffic')->where('domain', $d->domain)->where('company_id', $d->company_id)->where('day', '>=', now()->subDays(29)->toDateString())->sum('bytes')];
        } elseif ($d->status === 'suspended' && $d->suspended_by === 'platform') {
            $out['suspend_reason'] = $d->suspend_reason;
        }

        return $out;
    }
}
