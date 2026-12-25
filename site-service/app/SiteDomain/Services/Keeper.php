<?php

namespace App\SiteDomain\Services;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnLock;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** 每分钟任务。各件事互不影响：一件失败只记日志。 */
class Keeper
{
    public function __construct(
        private readonly CdnSettings $settings,
        private readonly DomainEngine $engine,
        private readonly DomainService $domains,
        private readonly CdnManager $cdn,
        private readonly Egress $egress,
        private readonly Traffic $traffic,
        private readonly OriginManifest $manifest,
        private readonly Rerender $rerender,
        private readonly Notices $notices,
        private readonly Purger $purger,
    ) {}

    /** @return array{domains: int, rerendered: int} */
    public function tick(int $budget = 240): array
    {
        $out = ['domains' => 0, 'rerendered' => 0];
        if (! CdnSettings::switchOn()) {
            return $out;   // 总开关关：什么都不动，已有域名和官网机清单保持原样
        }
        $end = microtime(true) + $budget;
        $this->guard('plan', fn () => $this->syncCompanies());
        $this->guard('domains', function () use (&$out, $end): void {
            $ids = SiteDomain::query()->whereNotIn('status', ['removed', 'failed'])->whereNotNull('next_run_at')->where('next_run_at', '<=', now())->orderBy('next_run_at')->limit(200)->pluck('id');
            foreach ($ids as $id) {
                if (microtime(true) > $end) {
                    break;
                }
                $this->engine->advance((int) $id);
                $out['domains']++;
            }
        });
        $this->guard('origin', fn () => $this->syncOrigin());
        $this->every('whitelist', 600, fn () => $this->guard('whitelist', fn () => $this->syncWhitelist()));
        $this->guard('rotate', fn () => $this->finishRotation());
        $this->every('hourly', 3600, function (): void {
            $this->guard('egress', fn () => $this->egress->refreshAll());
            $this->guard('traffic', fn () => $this->traffic->collect());
            $this->guard('key', fn () => $this->keyExpiry());
        });
        $this->guard('rerender', function () use (&$out): void {
            $out['rerendered'] = $this->rerender->runPending();
        });
        $this->guard('manifest', fn () => $this->manifest->write());
        $this->guard('purge', fn () => $this->purger->closedSites());

        return $out;
    }

    private function guard(string $what, \Closure $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Log::error('site.domain.tick_failed', ['what' => $what, 'error' => class_basename($e), 'at' => basename($e->getFile()).':'.$e->getLine()]);
        }
    }

    private function every(string $key, int $seconds, \Closure $fn): void
    {
        if ((int) $this->settings->runtime('last_'.$key, 0) <= now()->timestamp - $seconds) {
            $this->settings->putRuntime('last_'.$key, now()->timestamp);
            $fn();
        }
    }

    /** 企业停用 / 套餐不含官网 → 自动暂停；恢复后自动继续。问不到时不动 */
    private function syncCompanies(): void
    {
        $sys = SiteActor::system();
        foreach (SiteDomain::query()->whereNotIn('status', ['removed', 'removing'])->get()->groupBy('company_id') as $cid => $list) {
            $site = Site::query()->where('company_id', $cid)->first();
            $why = match (true) {
                $site === null || str_starts_with((string) $site->maintenance_reason, 'company_') => 'company',
                ! $this->domains->planHasWebsite((int) $cid) => 'plan',
                default => null,
            };
            foreach ($list as $d) {
                try {
                    if ($why !== null && $d->status !== 'suspended') {
                        $this->domains->suspend($d, $why, '', $sys);
                    } elseif ($why === null && $d->status === 'suspended' && in_array($d->suspended_by, ['company', 'plan'], true)) {
                        $this->domains->resume($d, $sys);
                    }
                } catch (SiteException) {
                    // 状态刚变，下一分钟再看
                }
            }
        }
    }

    /** 过白结果每 10 分钟看一次（只查询，不提交）：没通过、通过、拖太久都告诉平台 */
    private function syncWhitelist(): void
    {
        $list = SiteDomain::query()->where('driver', $this->settings->driver())->whereNotIn('status', ['removed', 'removing'])->whereNotNull('whitelist_submitted_at')->limit(200)->get();
        foreach ($list as $d) {
            $old = $d->whitelist_status;
            if (! SiteDomain::whitelistWaiting($old) && ! SiteDomain::whitelistRejected($old)) {
                continue;
            }
            try {
                $r = $this->cdn->driver($d->driver)->whitelistFind($d->domain);
            } catch (CdnError $e) {
                Log::warning('site.domain.whitelist_check', ['id' => $d->id, 'code' => $e->errorCode]);

                return;
            }
            if ($r === null || ($r['status'] === $old && SiteDomain::whitelistRejected($old))) {
                continue;
            }
            if ($r['status'] !== $old) {
                $d->update(['whitelist_status' => $r['status']]);
                DomainEvent::log($d, 'whitelist.status', '过白状态：'.$r['text']);
            }
            if (SiteDomain::whitelistRejected($r['status'])) {
                $this->notices->platform($d->simulated(), 'wl_bad:'.$d->id.':'.$r['status'], '官网域名过白没有通过', $d->display.'：'.$r['text'].'。国内访客会看到机房的拦截页，证书也先不申请；同一机房同一域名不能重复提交，请联系 CDN 客服处理', $d);
            } elseif (! SiteDomain::whitelistWaiting($r['status'])) {
                $this->notices->platform($d->simulated(), 'wl_ok:'.$d->id, '官网域名过白有结果了', $d->display.'：'.$r['text'].($d->status === 'failed' ? '。请到域名管理点「重查」继续' : '。系统会自动继续'), $d);
                $d->status === 'pending_cname' && SiteDomain::query()->whereKey($d->id)->where('status', 'pending_cname')->update(['next_run_at' => now()]);
            } elseif ($d->whitelist_submitted_at->lte(now()->subDay()) && ! DomainEvent::query()->where(['domain_id' => $d->id, 'action' => 'whitelist.slow'])->exists()) {
                DomainEvent::log($d, 'whitelist.slow', '过白提交超过 1 天还没有结果');
                $this->notices->platform($d->simulated(), 'wl_slow:'.$d->id, '官网域名过白超过 1 天没有结果', $d->display.'：'.$r['text'].'。请联系 CDN 客服催一下', $d);
            }
        }
    }

    /** 平台改了回源端口 / 协议 / 地址：已经建好的 CDN 网站跟着改 */
    private function syncOrigin(): void
    {
        $data = $this->settings->data();
        if ($this->settings->missing() !== [] || (int) $this->settings->runtime('origin_retry', 0) > now()->timestamp) {
            return;
        }
        $want = sha1((string) json_encode($data['origin']));
        foreach (CdnResource::query()->where(['driver' => $this->settings->driver(), 'kind' => 'server', 'status' => 'ready'])->where('scope', '<>', 'livecheck')->get() as $s) {
            if ($s->meta('origin') === $want) {
                continue;
            }
            try {
                CdnLock::run($s->driver, $s->scope, fn () => $this->engine->origin($this->cdn->driver($s->driver), $s, $data));
            } catch (CdnError $e) {
                $this->settings->putRuntime('origin_retry', now()->timestamp + max(300, $e->retryAfter));
                DomainEvent::log(null, 'cdn.origin_failed', $e->getMessage(), null, null, null, $e->errorCode);
                $this->notices->platform($s->driver === 'fake', 'origin:'.now()->toDateString(), '官网 CDN 的源站没改成功', '回源端口或地址的改动还没同步到 CDN，系统每 5 分钟重试：'.$e->getMessage());

                return;
            }
        }
    }

    // ------------------------------------------------------------------ 回源密钥

    public function rotateKeys(SiteActor $actor): int
    {
        $n = 0;
        foreach (CdnResource::query()->where(['driver' => $this->settings->driver(), 'kind' => 'server'])->get() as $s) {
            if ($s->secret_prev_enc !== null) {
                continue;   // 上一次还没轮换完
            }
            $s->update(['secret_prev_enc' => $s->secret_enc, 'secret_enc' => Str::random(48), 'meta' => ['rotate_at' => now()->timestamp] + ($s->meta ?? [])]);
            $n++;
        }
        DomainEvent::log(null, 'origin_key.rotate', '轮换回源密钥，网站数 '.$n, $actor);
        $this->manifest->write();

        return $n;
    }

    /** 新旧密钥先一起下发 → 3 分钟后 CDN 换成新的 → 再过 30 分钟丢掉旧的 */
    private function finishRotation(): void
    {
        foreach (CdnResource::query()->where(['driver' => $this->settings->driver(), 'kind' => 'server', 'status' => 'ready'])->whereNotNull('secret_prev_enc')->get() as $s) {
            $want = sha1('k'.$s->secret_enc);
            $ipOnly = $this->settings->authMode($s->driver) === 'ip_only';
            if ($s->meta('key_applied') === $want || $ipOnly) {
                if ((int) $s->meta('applied_at', 0) < now()->timestamp - 1800) {
                    $s->update(['secret_prev_enc' => null]);
                }

                continue;
            }
            if ((int) $s->meta('rotate_at', 0) > now()->timestamp - 180) {
                continue;
            }
            CdnLock::run($s->driver, $s->scope, function () use ($s): void {
                $this->engine->originKey($this->cdn->driver($s->driver), $s);
                $s->putMeta(['applied_at' => now()->timestamp]);
            });
        }
    }

    /** 套餐升级后重新试请求头 */
    public function retryOriginAuth(SiteActor $actor): void
    {
        try {
            foreach (CdnResource::query()->where(['driver' => $this->settings->driver(), 'kind' => 'server', 'status' => 'ready'])->get() as $s) {
                CdnLock::run($s->driver, $s->scope, fn () => $this->engine->originKey($this->cdn->driver($s->driver), $s, true), 5);
            }
        } catch (CdnError $e) {
            throw new SiteException(502, $e->errorCode, $e->getMessage());
        }
        DomainEvent::log(null, 'origin_auth.retry', '重新尝试密钥请求头', $actor);
        $this->manifest->write();
    }

    private function keyExpiry(): void
    {
        $r = $this->settings->row();
        if ($r->driver === 'fake' || $r->key_expires_on === null || (string) config('site_domain.access_key_id', '') !== '') {
            return;
        }
        $on = substr((string) $r->key_expires_on, 0, 10);
        $left = (int) now()->startOfDay()->diffInDays(CarbonImmutable::parse($on)->startOfDay(), false);
        $lv = $left <= 7 ? 7 : ($left <= 30 ? 30 : 0);
        $k = $on.':'.$lv;
        if ($lv === 0 || $this->settings->runtime('key_notice') === $k) {
            return;
        }
        $this->settings->putRuntime('key_notice', $k);
        $this->notices->platform(false, 'cdnkey:'.$k, $left < 0 ? '官网 CDN 密钥已过期' : '官网 CDN 密钥还有 '.$left.' 天过期', '过期后新域名接入、证书续期会停。请在 007CDN 创建新密钥，填到平台的 CDN 设置里');
    }
}
