<?php

namespace App\SiteDomain\Services;

use App\SiteDomain\Cdn\CdnDriver;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnLock;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Dns\DnsChecker;
use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Support\DomainName;
use App\SiteDomain\Support\Redact;
use App\SiteDomain\Support\Texts;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 状态机（契约 51 §2）：pending_txt → verified → cdn_creating → pending_cname → cert_issuing → active。
 *   - 每个域名一把锁，同一个 CDN 网站的写操作再加一把（CdnLock）；
 *   - 改状态都带「现在还是不是原来那个状态」的条件，用户中途删除 / 平台停用优先；
 *   - 每一步都能重跑；失败退避重试，超过次数转 failed，记住停在哪一步。
 */
class DomainEngine
{
    /** 平台侧的问题：一直等，不判客户失败 */
    private const WAITING = ['CDN_KEY_INVALID', 'CDN_NO_CREDENTIALS', 'CDN_BILLING_INVALID', 'CDN_RATE_LIMITED', 'CDN_BUSY'];

    public function __construct(
        private readonly CdnSettings $settings,
        private readonly CdnManager $cdn,
        private readonly DnsChecker $dns,
        private readonly Egress $egress,
        private readonly Notices $notices,
        private readonly Rerender $rerender,
        private readonly Purger $purger,
    ) {}

    public function advance(int $id): ?SiteDomain
    {
        $lock = Cache::lock('sitedom:d:'.$id, 900);
        if (! $lock->get()) {
            return null;
        }
        try {
            for ($i = 0; $i < 8; $i++) {
                $d = SiteDomain::query()->find($id);
                if ($d === null || $d->status === 'removed') {
                    return $d;
                }
                $before = $d->status;
                try {
                    $this->step($d);
                } catch (StaleState) {
                    continue;
                } catch (CdnError $e) {
                    $this->onError($d, $e);
                } catch (Throwable $e) {
                    Log::error('site.domain.step_failed', ['id' => $id, 'status' => $before, 'error' => class_basename($e), 'at' => basename($e->getFile()).':'.$e->getLine()]);
                    $this->onError($d, new CdnError('INTERNAL', '内部错误（'.class_basename($e).'）', true));
                }
                $now = SiteDomain::query()->find($id);
                if ($now === null || $now->status === $before || in_array($now->status, ['active', 'failed', 'removed'], true)) {
                    return $now;
                }
                if ($now->status === 'pending_cname' && $now->next_run_at?->isFuture()) {
                    return $now;   // 刚从申请证书退回来：等到点再试，别在同一轮里又去申请
                }
            }

            return SiteDomain::query()->find($id);
        } finally {
            $lock->release();
        }
    }

    private function step(SiteDomain $d): void
    {
        match ($d->status) {
            'pending_txt' => $this->pendingTxt($d),
            'verified' => $this->verified($d),
            'cdn_creating' => $this->creating($d),
            'pending_cname' => $this->pendingCname($d),
            'cert_issuing' => $this->certIssuing($d),
            'active' => $this->active($d),
            'suspended' => $this->suspended($d),
            'removing' => $this->removing($d),
            default => $this->wait($d, null),
        };
    }

    // ------------------------------------------------------------------ 验证归属

    private function pendingTxt(SiteDomain $d): void
    {
        if ($d->created_at->lte(now()->subDays((int) config('site_domain.txt_ttl_days', 7)))) {
            $this->to($d, 'removed', ['live_key' => null, 'claim_key' => null, 'remove_reason' => 'txt_expired', 'next_run_at' => null], '超过 7 天没有验证，自动取消');

            return;
        }
        $r = $this->dns->txt($d);
        $this->seen($d, 'txt', $r);
        if ($r['ok'] !== true) {
            $this->wait($d, $this->dnsDelay($d->created_at), $r['ok'] === null ? 'DNS_UNAVAILABLE' : 'TXT_NOT_FOUND');

            return;
        }
        if ($this->notAllowed($d)) {
            return;
        }
        $this->verifyTxt($d);
    }

    /** 平台主域名下的再核对一遍：加完以后换了官方企业、放进了保留名单的，不能接着往下走 */
    private function notAllowed(SiteDomain $d): bool
    {
        if (! DomainName::under($d->domain, [CdnSettings::zone()]) || $this->settings->platformProblem($d->domain, (int) $d->company_id) === null) {
            return false;
        }
        $this->fail($d, $d->status, 'DOMAIN_NOT_ALLOWED', '平台域名，不允许这家企业绑定', false);

        return true;
    }

    /** TXT 已确认：占住域名（唯一约束保证同时只有一家） */
    private function verifyTxt(SiteDomain $d): void
    {
        try {
            $this->to($d, 'verified', ['claim_key' => $d->domain, 'txt_verified_at' => now(), 'next_run_at' => now(),
                'icp_review' => $d->icp_review === 'approved' ? 'approved' : ($this->settings->reviewRequired() ? 'pending' : 'not_required')], 'TXT 验证通过');
        } catch (UniqueConstraintViolationException) {
            $this->fail($d, 'pending_txt', 'DOMAIN_TAKEN', '域名已被其他企业验证绑定', false);

            return;
        }
        if ($d->icp_review === 'pending') {
            $this->notices->platform($d->simulated(), 'icp:'.$d->id.':'.$d->txt_verified_at->timestamp, '有官网域名等待确认备案', $d->display.'，备案号 '.$d->icp, $d);
        }
    }

    private function verified(SiteDomain $d): void
    {
        if ($this->notAllowed($d)) {
            return;
        }
        if ($d->icp_review === 'pending' && ! $this->settings->reviewRequired()) {
            $d->update(['icp_review' => 'not_required']);
        }
        if ($d->icp_review === 'rejected') {
            $this->wait($d, null, 'ICP_REJECTED');

            return;
        }
        if ($d->icp_review === 'pending' || ! $this->canCreate($d)) {
            $this->wait($d, now()->addMinutes(10));

            return;
        }
        $this->to($d, 'cdn_creating', ['next_run_at' => now(), 'attempts' => 0], '开始接入 CDN');
    }

    private function canCreate(SiteDomain $d): bool
    {
        return $this->settings->enabled() && $this->settings->driver() === $d->driver && $this->settings->missing() === [];
    }

    /**
     * 往 CDN 加域名前的硬门：归属已验证 + 有备案号 + 平台已确认（海外集群且平台关了确认除外）。
     * 状态机本来就走不到这里，这是第二道——大陆节点没备案的域名一个都不能加。
     */
    private function gate(SiteDomain $d): void
    {
        $f = SiteDomain::query()->find($d->id);
        $reviewed = $f !== null && ($f->icp_review === 'approved' || ($f->icp_review === 'not_required' && ! $this->settings->reviewRequired()));
        if ($f === null || $f->txt_verified_at === null || $f->claim_key !== $f->domain || trim((string) $f->icp) === '' || $f->icp_declared_at === null || ! $reviewed) {
            throw new CdnError('ICP_GATE', '没有完成归属验证或备案确认，拒绝接入 CDN');
        }
        if ($f->status !== $d->status) {
            throw new StaleState;
        }
    }

    // ------------------------------------------------------------------ 建 CDN

    private function creating(SiteDomain $d): void
    {
        $this->gate($d);
        if (! $this->canCreate($d)) {
            $this->wait($d, now()->addMinutes(10));

            return;
        }
        $drv = $this->cdn->driver($d->driver);
        $scope = $this->scope($d);
        CdnLock::run($d->driver, $scope, function () use ($d, $drv, $scope): void {
            $server = $this->server($d->driver, $scope) ?? CdnResource::query()->create(['driver' => $d->driver, 'kind' => 'server', 'scope' => $scope,
                'name' => 'jdysite-'.str_replace(':', '', $scope).'-'.bin2hex(random_bytes(4)), 'secret_enc' => Str::random(48)]);
            // 先登记域名再提交：中途断了，解绑时也知道要清什么
            $res = $this->res($d, 'domain') ?? $this->register($d, 'domain', $scope, $d->domain);
            $data = $this->settings->data();
            $this->gate($d);
            $drv->ensureSite($server, $d->domain, $data);
            $this->configure($drv, $server, $data);
            $this->gate($d);
            if ($data['host_mode'] === 'header') {
                $h = $this->res($d, 'header') ?? $this->register($d, 'header', $scope, 'X-Jdy-Site-Host:'.$d->domain);
                $drv->setRequestHeader($server, $h, 'X-Jdy-Site-Host', $d->domain, [$d->domain]);
            }
            $drv->addDomain($server, $res);
            $this->to($d, 'pending_cname', ['cname_target' => $server->cname, 'cname_since' => now(), 'next_run_at' => now(), 'attempts' => 0], '已接入 CDN，等待 CNAME');
        });
    }

    /** 网站级设置：只在没设过或设置变了时才写 */
    private function configure(CdnDriver $drv, CdnResource $server, array $data): void
    {
        $this->origin($drv, $server, $data);
        // 出口 IP 先到位：名单空时官网机会拒绝一切
        if ($this->egress->current($drv->name()) === [] || (int) $server->meta('egress_at', 0) < now()->timestamp - 3600) {
            try {
                $this->egress->refreshServer($drv, $server);
                $server->putMeta(['egress_at' => now()->timestamp]);
            } catch (CdnError $e) {
                if ($this->egress->effective($drv->name()) === []) {
                    throw $e;
                }
            }
        }
        $this->originKey($drv, $server);
        $sec = sha1((string) json_encode($data['security']));
        if ($server->meta('security') !== $sec) {
            $skipped = $drv->setSecurity($server, $data['security']);
            $server->putMeta(['security' => $sec]);
            if ($skipped !== []) {
                DomainEvent::log(null, 'cdn.security_skipped', '套餐不支持或被拒，没有打开：'.implode('、', $skipped));
            }
        }
        $cache = sha1((string) json_encode($data['cache']));
        if ($server->meta('cache') !== $cache) {
            try {
                $drv->setCache($server, (int) $data['cache']['html_ttl'], (int) $data['cache']['asset_ttl']);
            } catch (CdnError $e) {
                if (! in_array($e->errorCode, ['CDN_FORBIDDEN', 'CDN_REJECTED'], true)) {
                    throw $e;
                }
                DomainEvent::log(null, 'cdn.cache_skipped', $e->getMessage(), null, null, null, $e->errorCode);
            }
            $server->putMeta(['cache' => $cache]);
        }
    }

    /** 源站（协议 / 地址 / 端口 / 回源 Host）和平台设置对齐；没变过就不问 CDN */
    public function origin(CdnDriver $drv, CdnResource $server, array $data): void
    {
        $want = sha1((string) json_encode($data['origin']));
        if ($server->meta('origin') === $want) {
            return;
        }
        $hh = $drv->applyOrigin($server, $data['origin']);
        $server->putMeta(['origin' => $want]);
        DomainEvent::log(null, 'cdn.origin', '源站已设为 '.$data['origin']['scheme'].' 端口 '.$data['origin']['port']);
        if ($hh !== $data['origin']['host_header']) {
            DomainEvent::log(null, 'cdn.host_header', 'CDN 自己填了回源 Host「'.mb_substr($hh, 0, 100).'」，访客域名可能传不到官网机', null, null, null, 'CDN_HOST_HEADER');
            $this->notices->platform($drv->simulated(), 'hosthdr:'.now()->toDateString(), '官网 CDN 的回源 Host 不是空的', '客户域名可能打不开或串站，请先不要开通新域名，联系运维核对');
        }
    }

    /** 回源密钥头。套餐不支持（403）→ 出口 IP 名单不空才允许退到「只靠 IP」；名单空就停下 */
    public function originKey(CdnDriver $drv, CdnResource $server, bool $force = false): void
    {
        if (! $force && $this->settings->authMode($drv->name()) === 'ip_only') {
            return;
        }
        $want = sha1('k'.$server->secret_enc);
        if (! $force && $server->meta('key_applied') !== null && (int) $server->meta('rotate_at', 0) > now()->timestamp - 180) {
            return;   // 刚轮换：先等官网机同步到新密钥
        }
        if (! $force && $server->meta('key_applied') === $want) {
            return;
        }
        $h = CdnResource::query()->firstOrCreate(['driver' => $drv->name(), 'kind' => 'header', 'name' => 'X-Jdy-Origin-Key@'.$server->name], ['scope' => $server->scope]);
        try {
            $drv->setRequestHeader($server, $h, 'X-Jdy-Origin-Key', (string) $server->secret_enc);
        } catch (CdnError $e) {
            if ($e->errorCode !== 'CDN_FORBIDDEN') {
                throw $e;
            }
            if ($this->egress->effective($drv->name()) === []) {
                throw new CdnError('CDN_ORIGIN_UNPROTECTED', '套餐不支持回源请求头，又没有拿到回源 IP 名单，不能接入');
            }
            $this->setAuth($drv->name(), 'ip_only', false, 'CDN 拒绝设置回源请求头（多半是套餐没有「HTTP 报头」权益），现在只靠回源 IP 名单校验。升级套餐后点「重新尝试」。');
            DomainEvent::log(null, 'cdn.header_unsupported', $e->getMessage(), null, null, null, $e->errorCode);
            $this->notices->platform($drv->simulated(), 'ip_only:'.now()->toDateString(), '官网 CDN 只能靠 IP 名单校验', '套餐不支持回源密钥请求头，强度较低，可在平台的 CDN 设置里查看');

            return;
        }
        $server->putMeta(['key_applied' => $want]);
        $this->setAuth($drv->name(), 'header_ip', true, null);
    }

    private function setAuth(string $driver, string $mode, bool $supported, ?string $warning): void
    {
        $this->settings->putRuntime('origin_auth', static fn ($old): array => [$driver => ['mode' => $mode, 'header_supported' => $supported, 'warning' => $warning]] + (array) $old);
    }

    // ------------------------------------------------------------------ 等 CNAME

    private function pendingCname(SiteDomain $d): void
    {
        $code = $this->notReady($d);
        if ($code === null) {
            $this->to($d, 'cert_issuing', ['cert_status' => 'none', 'next_run_at' => now(), 'attempts' => 0], '解析已生效，开始签发证书');

            return;
        }
        if ($d->cname_since->lte(now()->subDays((int) config('site_domain.cname_timeout_days', 30)))) {
            $this->fail($d, 'pending_cname', 'CNAME_TIMEOUT', '等待 CNAME 超过 30 天', true);

            return;
        }
        $this->wait($d, $this->dnsDelay($d->cname_since), $code);
    }

    /** 现在能不能申请证书；不能时返回原因。申请被拒也算次数，所以宁可多等几分钟 */
    private function notReady(SiteDomain $d): ?string
    {
        $r = $this->dns->ready($d, $d->simulated() ? [] : $this->egress->effective($d->driver));
        $this->seen($d, 'cname', $r);
        if ($r['mixed']) {
            return 'DNS_SPREADING';   // 有一家还是旧的就等，这时 CDN 说好了也不算
        }
        if ($r['ok'] === null) {
            return 'DNS_UNAVAILABLE';
        }
        if (! $r['ok'] && ! $r['flat']) {
            return 'CNAME_NOT_FOUND';
        }
        if (! $d->simulated()) {
            $server = $this->serverOf($d);
            $m = $server === null ? null : $this->cdn->driver($d->driver)->checkDns($server, $d->domain)['matches'];
            if (! $r['ok'] && $m !== true) {
                return 'CNAME_NOT_FOUND';   // 根域名换成了 A、地址又不认识：以 CDN 的检查为准
            }
            if ($m === false) {
                return 'DNS_SPREADING';
            }
        }

        return match (true) {
            SiteDomain::whitelistRejected($d->whitelist_status) => 'WHITELIST_REJECTED',
            SiteDomain::whitelistWaiting($d->whitelist_status) => 'WHITELIST_WAITING',
            default => null,
        };
    }

    /** 还不能申请证书：退回等解析，好了自动再来 */
    private function backToDns(SiteDomain $d, string $code, int $minutes): void
    {
        $this->to($d, 'pending_cname', ['cert_status' => 'none', 'attempts' => 0, 'next_run_at' => now()->addMinutes($minutes), 'error_code' => $code, 'error_message' => null, 'error_retryable' => true]
            + ($d->cname_since === null || $d->cname_since->lte(now()->subDay()) ? ['cname_since' => now()] : []), Texts::error($code)[0]);
    }

    // ------------------------------------------------------------------ 证书

    private function certIssuing(SiteDomain $d): void
    {
        $drv = $this->cdn->driver($d->driver);
        $server = $this->serverOf($d) ?? throw new CdnError('CDN_NOT_REGISTERED', '找不到登记的 CDN 网站');
        $cert = $this->res($d, 'certificate') ?? $this->register($d, 'certificate', $server->scope, $d->domain);
        if ($cert->meta('retry') === true) {
            // 失败后重试：旧的签好了就用，没签好就删掉重新申请
            $ok = false;
            if ($cert->remote_id !== null) {
                try {
                    $ok = $drv->certStatus($cert)['status'] === 'issued';
                } catch (CdnError $e) {
                    if ($e->errorCode !== 'CDN_NOT_FOUND') {
                        throw $e;
                    }
                }
                $ok || $drv->deleteCert($cert);
            }
            $cert->update(['meta' => null] + ($ok ? [] : ['remote_id' => null, 'submitted_at' => null, 'status' => 'creating']));
        }
        if ($cert->remote_id === null) {
            // 每 7 天最多申请几次，免得撞上签发机构的频率限制
            $fresh = $cert->submitted_at === null;
            if ($fresh) {
                if ($d->cert_requested_at !== null && $d->cert_requested_at->lt(now()->subDays(7))) {
                    $d->update(['cert_requests' => 0]);
                }
                if (($code = $this->notReady($d)) !== null) {
                    $this->backToDns($d, $code, 1);   // 重试时解析又变了、过白还没通过
                    CdnLock::run($d->driver, $server->scope, fn () => $this->syncRedirect($drv, $server));

                    return;
                }
                if ($d->cert_requests >= (int) config('site_domain.cert_max_requests', 3)) {
                    $this->fail($d, 'cert_issuing', 'CERT_LIMIT', '7 天内申请证书次数达到上限', true, ['cert_status' => 'failed']);

                    return;
                }
            }
            CdnLock::run($d->driver, $server->scope, function () use ($d, $drv, $server, $cert, $fresh): void {
                $this->gate($d);
                $this->syncRedirect($drv, $server);
                if ($fresh) {
                    $d->update(['cert_requests' => $d->cert_requests + 1, 'cert_requested_at' => now()]);
                }
                try {
                    $drv->requestCert($server, $cert, $d->domain, (string) $this->settings->data()['le_email']);
                } catch (CdnError $e) {
                    if ($fresh && $e->errorCode === 'CDN_REJECTED' && ! $e->uncertain) {
                        // CDN 当场拒绝，没有交给签发机构：不占「7 天几次」
                        $d->update(['cert_requests' => max(0, $d->cert_requests - 1)]);
                        if (preg_match('/DNS|解析/u', $e->getMessage()) === 1) {
                            DomainEvent::log($d, 'cert.dns_pending', $e->getMessage(), null, null, null, $e->errorCode);
                            $this->backToDns($d, 'DNS_SPREADING', 10);
                            $this->syncRedirect($drv, $server);

                            return;
                        }
                    }
                    throw $e;
                }
            });
            if ($d->status !== 'cert_issuing') {
                return;
            }
            $d->update(['cert_status' => 'issuing']);
        }
        $s = $drv->certStatus($cert);
        if ($s['status'] === 'issued') {
            CdnLock::run($d->driver, $server->scope, function () use ($d, $drv, $server, $cert, $s): void {
                $this->gate($d);
                $drv->bindCert($server, $cert);
                $hasPrimary = SiteDomain::query()->where(['site_id' => $d->site_id, 'status' => 'active', 'is_primary' => true])->exists();
                $this->to($d, 'active', ['cert_status' => 'issued', 'cert_expires_at' => $s['expires_at'], 'cert_notice' => null, 'cert_renewed_at' => null, 'activated_at' => now(), 'is_primary' => ! $hasPrimary,
                    'dns_fail_days' => 0, 'attempts' => 0, 'next_run_at' => now()->addDay()], '证书已签发，域名生效');
                $this->rerender->request($d->site_id);
                $this->syncRedirect($drv, $server);
            });

            return;
        }
        $late = $d->cert_requested_at !== null && $d->cert_requested_at->lt(now()->subMinutes((int) config('site_domain.cert_timeout_minutes', 120)));
        if ($s['status'] === 'failed' || $late) {
            $code = $s['status'] === 'failed' ? 'CERT_FAILED' : 'CERT_TIMEOUT';
            $this->fail($d, 'cert_issuing', $code, $s['message'] !== '' ? $s['message'] : ($late ? '签发超时' : '签发失败'), true, ['cert_status' => 'failed']);
            // 有域名退出签发，跳转 https 可以重新打开了
            CdnLock::run($d->driver, $server->scope, fn () => $this->syncRedirect($drv, $server));

            return;
        }
        $this->wait($d, now()->addMinute());
    }

    /**
     * 跳转 https 是整个 CDN 网站一个开关：有域名正在签证书（http-01 走 80）时先关，都签完且至少有一个生效的才开。
     */
    private function syncRedirect(CdnDriver $drv, CdnResource $server): void
    {
        $names = CdnResource::query()->where(['driver' => $server->driver, 'kind' => 'domain', 'scope' => $server->scope])->pluck('domain_id');
        $st = SiteDomain::query()->whereIn('id', $names)->pluck('status');
        $want = $st->contains('active') && ! $st->contains('cert_issuing');
        if ($server->meta('redirect') !== $want) {
            $drv->setRedirect($server, $want);
            $server->putMeta(['redirect' => $want]);
        }
    }

    // ------------------------------------------------------------------ 已生效：每天复查

    private function active(SiteDomain $d): void
    {
        $txt = $this->dns->txt($d);
        $cname = $this->dns->cname($d);
        $this->seen($d, 'txt', $txt);
        $this->seen($d, 'cname', $cname);
        $drv = $this->cdn->driver($d->driver);
        $c = $cname['ok'];
        if ($c === false && ! $d->simulated() && ($server = $this->serverOf($d)) !== null) {
            $m = $drv->checkDns($server, $d->domain)['matches'];
            $c = $m === true ? true : $c;
        }
        if ($txt['ok'] === null || $c === null) {
            $this->wait($d, now()->addHour(), 'DNS_UNAVAILABLE');   // 查不到结果不算失效

            return;
        }
        if ($txt['ok'] && $c) {
            $d->dns_fail_days > 0 && DomainEvent::log($d, 'dns.recovered', '解析恢复正常');
            $d->update(['dns_fail_days' => 0]);
        } else {
            // 同一天只记一次（后面的步骤失败重跑、平台手动复查都不重复计）
            $today = now()->toDateString();
            $n = $d->dns_fail_days + (($d->dns_seen['fail_day'] ?? null) === $today && $d->dns_fail_days > 0 ? 0 : 1);
            $d->update(['dns_fail_days' => $n, 'dns_seen' => ['fail_day' => $today] + ($d->dns_seen ?? [])]);
            $what = $txt['ok'] ? 'CNAME 解析' : 'TXT 验证记录';
            DomainEvent::log($d, 'dns.broken', $what.'失效，连续第 '.$n.' 天');
            $limit = (int) config('site_domain.dns_unbind_days', 7);
            if ($n >= $limit) {
                $this->notices->company($d, 'unbind:'.now()->toDateString(), '官网域名已自动解绑', $d->display.' 的'.$what.'连续 '.$n.' 天失效，已自动解绑。需要的话请重新绑定');
                $this->to($d, 'removing', ['remove_reason' => 'dns_broken', 'remove_requested_at' => now(), 'next_run_at' => now(), 'attempts' => 0], $what.'连续失效，自动解绑');

                return;
            }
            if ($n === (int) config('site_domain.dns_notify_days', 3)) {
                $this->notices->company($d, 'dns:'.now()->toDateString(), '官网域名解析失效', $d->display.' 的'.$what.'已连续 '.$n.' 天失效，第 '.$limit.' 天会自动解绑，请尽快检查');
            }
        }
        $this->certCheck($d, $drv);
        $this->wait($d, now()->addDay(), $txt['ok'] && $c ? null : ($txt['ok'] ? 'CNAME_NOT_FOUND' : 'TXT_NOT_FOUND'));
    }

    private function certCheck(SiteDomain $d, CdnDriver $drv): void
    {
        $cert = $this->res($d, 'certificate');
        if ($cert === null || $cert->remote_id === null) {
            return;
        }
        $s = $drv->certStatus($cert);
        if ($s['expires_at'] !== null) {
            if ($d->cert_expires_at !== null && $s['expires_at']->gt($d->cert_expires_at->addDay())) {
                DomainEvent::log($d, 'cert.renewed', '证书已续期到 '.$s['expires_at']->toDateString());
                $d->update(['cert_notice' => null, 'cert_renewed_at' => null]);
                // 续期后确认还绑着（有的 CDN 续期会换编号）
                if (($server = $this->serverOf($d)) !== null) {
                    CdnLock::run($d->driver, $server->scope, fn () => $drv->bindCert($server, $cert));
                }
            }
            $d->update(['cert_expires_at' => $s['expires_at'], 'cert_status' => 'issued']);
        }
        if ($d->cert_expires_at === null) {
            return;
        }
        $left = (int) floor(now()->diffInDays($d->cert_expires_at, false));
        if ($left > 30) {
            return;
        }
        $d->update(['cert_status' => 'expiring']);
        // 提醒放在续期前：续期接口报错也要提醒。30 天那档等试过一次续期没成再发，免得每次自动续期都打扰
        $level = $left <= 7 ? 7 : ($d->cert_renewed_at !== null ? 30 : null);
        if ($level !== null && ($d->cert_notice === null || $d->cert_notice > $level)) {
            $d->update(['cert_notice' => $level]);
            $this->notices->platform($d->simulated(), 'cert:'.$d->id.':'.$level.':'.$d->cert_expires_at->timestamp, '官网证书快到期', $d->display.' 的证书还剩 '.max(0, $left).' 天，自动续期没有成功', $d);
            if ($level === 7) {
                $this->notices->company($d, 'cert:'.$d->cert_expires_at->timestamp, '官网证书快到期', $d->display.' 的 HTTPS 证书还剩 '.max(0, $left).' 天，平台正在处理；请确认域名解析没有改动');
            }
        }
        if ($d->cert_renewed_at === null || $d->cert_renewed_at->lt(now()->subDays(3))) {
            $d->update(['cert_renewed_at' => now()]);
            try {
                $drv->renewCert($cert);
                DomainEvent::log($d, 'cert.renew_requested', '还剩 '.$left.' 天，已提交续期');
            } catch (CdnError $e) {
                DomainEvent::log($d, 'cert.renew_failed', $e->getMessage(), null, null, null, $e->errorCode);
            }
        }
    }

    // ------------------------------------------------------------------ 停用 / 解绑

    /** 停用：从 CDN 摘掉域名、解绑证书；证书和占用都留着，恢复时不用重新签 */
    private function suspended(SiteDomain $d): void
    {
        $this->teardown($d, false);
        $this->wait($d, null);
    }

    private function removing(SiteDomain $d): void
    {
        $this->teardown($d, true);
        $this->to($d, 'removed', ['claim_key' => null, 'live_key' => null, 'is_primary' => false, 'next_run_at' => null], '已解绑');
    }

    /**
     * 固定顺序：解绑域名 → 证书换绑 → 删证书 → 删网站。每步先查后做，可以从任何一步重来。
     * 共用一个网站时只动这个域名自己的东西；还有别家在用就不删网站。
     */
    private function teardown(SiteDomain $d, bool $final): void
    {
        $dom = $this->res($d, 'domain');
        $cert = $this->res($d, 'certificate');
        $hdr = $this->res($d, 'header');
        if ($dom === null && $cert === null && $hdr === null) {
            return;
        }
        $scope = ($dom ?? $cert ?? $hdr)->scope;
        $drv = $this->cdn->driver($d->driver);
        CdnLock::run($d->driver, $scope, function () use ($d, $drv, $scope, $final, $dom, $cert, $hdr): void {
            $server = $this->server($d->driver, $scope);
            // 还有没有别的域名要用这个网站（停用的也算：恢复时 CNAME 目标不能变）
            $others = SiteDomain::query()->whereKeyNot($d->id)->whereNotIn('status', ['removed', 'removing', 'pending_txt', 'verified'])
                ->whereIn('id', CdnResource::query()->where(['driver' => $d->driver, 'kind' => 'domain', 'scope' => $scope])->pluck('domain_id'))->exists();
            // CDN 上已经没有了（404）= 这一步做完了
            $gone = static function (\Closure $fn): void {
                try {
                    $fn();
                } catch (CdnError $e) {
                    if ($e->errorCode !== 'CDN_NOT_FOUND') {
                        throw $e;
                    }
                }
            };
            $onCdn = $server !== null && $drv->adoptSite($server);
            $kept = false;
            if ($onCdn) {
                if ($dom !== null) {
                    // 停用、解绑：先清节点缓存再摘域名。后面的步骤重试时不重复清
                    if ($d->activated_at !== null && (int) $dom->meta('purged_at', 0) < now()->timestamp - 3600) {
                        $this->purger->domain($d, $server) && $dom->putMeta(['purged_at' => now()->timestamp]);
                    }
                    try {
                        $gone(fn () => $drv->removeDomain($server, $dom));
                    } catch (CdnError $e) {
                        // 有的 CDN 不让删最后一个域名：解绑时整个网站一起删；停用时留着，官网机那边已经不认这个域名
                        if (! in_array($e->errorCode, ['CDN_REJECTED', 'CDN_CONFLICT'], true) || $this->liveOnServer($d, $scope)) {
                            throw $e;
                        }
                        $kept = true;
                        DomainEvent::log($d, 'cdn.domain_kept', $e->getMessage(), null, null, null, $e->errorCode);
                    }
                }
                if ($hdr !== null) {
                    $gone(fn () => $drv->removeRequestHeader($server, $hdr));
                }
                if ($cert !== null) {
                    $gone(fn () => $drv->unbindCert($server, $cert));
                }
            }
            $hdr?->delete();
            if ($dom !== null && ! $kept) {
                $dom->update(['status' => 'creating', 'remote_id' => null, 'submitted_at' => null]);
            }
            if (! $final) {
                $onCdn && $gone(fn () => $this->syncRedirect($drv, $server));

                return;
            }
            if ($cert !== null) {
                if ($cert->remote_id === null && $cert->submitted_at !== null && $onCdn) {
                    $drv->adoptCert($server, $cert, $d->domain);
                }
                $drv->deleteCert($cert);
                $cert->delete();
            }
            if ($server !== null && ! $others) {
                $drv->deleteSite($server);
                CdnResource::query()->where(['driver' => $d->driver, 'scope' => $scope])->whereIn('kind', ['header', 'domain'])->delete();
                $server->delete();

                return;
            }
            $onCdn && $gone(fn () => $this->syncRedirect($drv, $server));
            // 没删掉的留着登记，以后删网站时才认得是自己的
            $kept ? $dom?->update(['domain_id' => null]) : $dom?->delete();
        });
        if ($d->activated_at !== null) {
            $this->rerender->request($d->site_id);
        }
    }

    private function liveOnServer(SiteDomain $d, string $scope): bool
    {
        return CdnResource::query()->where(['driver' => $d->driver, 'kind' => 'domain', 'scope' => $scope, 'status' => 'ready'])->where('domain_id', '<>', $d->id)->exists();
    }

    // ------------------------------------------------------------------ 资源登记

    private function scope(SiteDomain $d): string
    {
        return $this->res($d, 'domain')?->scope ?? ($this->settings->data()['site_mode'] === 'per_company' ? 'company:'.$d->company_id : 'shared');
    }

    private function server(string $driver, string $scope): ?CdnResource
    {
        return CdnResource::query()->where(['driver' => $driver, 'kind' => 'server', 'scope' => $scope])->orderByDesc('id')->first();
    }

    public function serverOf(SiteDomain $d): ?CdnResource
    {
        $r = $this->res($d, 'domain');
        $s = $r !== null ? $this->server($d->driver, $r->scope) : null;

        return $s?->remote_id !== null ? $s : null;
    }

    private function res(SiteDomain $d, string $kind): ?CdnResource
    {
        return CdnResource::query()->where(['driver' => $d->driver, 'kind' => $kind, 'domain_id' => $d->id])->first();
    }

    private function register(SiteDomain $d, string $kind, string $scope, string $name): CdnResource
    {
        // 只能接手没有主人的登记行
        return CdnResource::query()->where(['driver' => $d->driver, 'kind' => $kind, 'name' => $name])->whereNull('domain_id')->update(['domain_id' => $d->id, 'scope' => $scope]) === 1
            ? $this->res($d, $kind)
            : CdnResource::query()->create(['driver' => $d->driver, 'kind' => $kind, 'scope' => $scope, 'name' => $name, 'domain_id' => $d->id]);
    }

    // ------------------------------------------------------------------ 供服务层调用

    /** failed → 回到停下的那一步 */
    public function restart(SiteDomain $d): void
    {
        $step = in_array($d->failed_step, ['pending_txt', 'cdn_creating', 'pending_cname', 'cert_issuing'], true) ? $d->failed_step : 'pending_txt';
        if ($step === 'cert_issuing') {
            $this->res($d, 'certificate')?->putMeta(['retry' => true]);
        }
        $this->to($d, $step, ['failed_step' => null, 'attempts' => 0, 'next_run_at' => now(), 'cert_status' => 'none'] + ($step === 'pending_cname' ? ['cname_since' => now()] : [])
            + ($step === 'pending_txt' ? ['created_at' => now()] : []), '重新开始');
    }

    // ------------------------------------------------------------------ 状态

    /** 只有还停在原状态时才改；成功会清掉错误 */
    public function to(SiteDomain $d, string $status, array $attrs = [], string $message = ''): void
    {
        $from = $d->status;
        $attrs += ['error_code' => null, 'error_message' => null, 'error_retryable' => false];
        $u = new SiteDomain;
        $u->forceFill(['status' => $status] + $attrs);
        $n = SiteDomain::query()->whereKey($d->id)->where('status', $from)->update($u->getAttributes());
        if ($n !== 1) {
            throw new StaleState;
        }
        $d->refresh();
        DomainEvent::log($d, 'status', $message, null, $from, $status, $attrs['error_code']);
    }

    private function fail(SiteDomain $d, string $step, string $code, string $message, bool $retryable, array $attrs = []): void
    {
        $this->to($d, 'failed', $attrs + ['failed_step' => $step, 'error_code' => $code, 'error_message' => mb_substr(Redact::text($message), 0, 500), 'error_retryable' => $retryable, 'next_run_at' => null], $message);
    }

    private function wait(SiteDomain $d, ?CarbonInterface $at, ?string $code = null): void
    {
        SiteDomain::query()->whereKey($d->id)->where('status', $d->status)->update(['next_run_at' => $at, 'checked_at' => now(), 'attempts' => 0,
            'error_code' => $code, 'error_message' => null, 'error_retryable' => $code !== null && $code !== 'ICP_REJECTED']);
    }

    private function onError(SiteDomain $d, CdnError $e): void
    {
        $d->refresh();
        $n = $d->attempts + 1;
        $delay = max($e->retryAfter, min(3600, 60 * (2 ** min(6, $n - 1))));
        DomainEvent::log($d, 'error', $e->getMessage(), null, $d->status, null, $e->errorCode);
        if (in_array($e->errorCode, ['CDN_KEY_INVALID', 'CDN_NO_CREDENTIALS'], true)) {
            $this->notices->platform($d->simulated(), 'key:'.now()->toDateString(), '官网 CDN 密钥不可用', '密钥无效、过期或没有填写，域名接入已暂停，请到平台的 CDN 设置里更换');
        }
        if ($e->errorCode === 'CDN_BILLING_INVALID') {
            $this->notices->platform($d->simulated(), 'billing:'.now()->toDateString(), '官网 CDN 套餐不可用', $e->getMessage().'。域名接入已暂停，请到平台的 CDN 设置里重新选择');
        }
        // 清理类和已生效的不能停：一直重试，久了告诉平台
        $forever = in_array($d->status, ['removing', 'suspended', 'active'], true) || in_array($e->errorCode, self::WAITING, true);
        if (! $forever && (! $e->retryable || $n >= (int) config('site_domain.max_attempts', 8))) {
            try {
                $this->fail($d, $d->status, $e->errorCode, $e->getMessage(), $e->errorCode !== 'ICP_GATE');
            } catch (StaleState) {
            }

            return;
        }
        if ($forever && $n === (int) config('site_domain.max_attempts', 8)) {
            $this->notices->platform($d->simulated(), 'stuck:'.$d->id.':'.now()->toDateString(), '官网域名处理卡住', $d->display.'（'.$d->status.'）连续失败：'.$e->errorCode, $d);
        }
        SiteDomain::query()->whereKey($d->id)->where('status', $d->status)->update(['attempts' => $n, 'next_run_at' => now()->addSeconds($delay), 'error_code' => $e->errorCode,
            'error_message' => mb_substr(Redact::text($e->getMessage()), 0, 500), 'error_retryable' => true]);
    }

    /** @param  array{ok: ?bool, seen: list<string>}  $r */
    public function seen(SiteDomain $d, string $k, array $r): void
    {
        $s = $d->dns_seen ?? [];
        // 查询服务没答复时保留上次结果
        if ($r['ok'] !== null || ! isset($s[$k])) {
            $s[$k] = ['ok' => $r['ok'], 'seen' => $r['seen'], 'at' => now()->toIso8601String()];
        }
        $d->update(['dns_seen' => $s, 'checked_at' => now()]);
    }

    private function dnsDelay(CarbonInterface $since): CarbonInterface
    {
        return match (true) {
            $since->gt(now()->subHour()) => now()->addMinute(),
            $since->gt(now()->subDay()) => now()->addMinutes(5),
            default => now()->addMinutes(30),
        };
    }
}
