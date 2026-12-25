<?php

namespace App\SiteDomain\Services;

use App\Site\Models\Site;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;

/**
 * 清 CDN 节点缓存。只在内容「不该再看到」时清：撤回、下线、维护、停用、解绑。平时发布靠短缓存，不清。
 * 刷新额度所有企业共用；一个域名 http、https 各一条。清不掉只记日志，不挡住停用和解绑。
 */
class Purger
{
    public function __construct(private readonly CdnSettings $settings, private readonly CdnManager $cdn, private readonly Notices $notices) {}

    public function domain(SiteDomain $d, ?CdnResource $server): bool
    {
        if ($server === null || $server->remote_id === null) {
            return true;
        }
        $limit = (int) config('site_domain.purge_limit', 1000);
        if ((int) $this->settings->runtime('purge_used', 0) + 2 > $limit) {
            $this->failed($d, 'CDN_PURGE_QUOTA', '本期刷新额度（'.$limit.' 条）用完了');

            return false;
        }
        try {
            foreach (['http', 'https'] as $s) {
                $this->cdn->driver($d->driver)->purge($server, $s.'://'.$d->domain.'/');
                $this->settings->putRuntime('purge_used', static fn ($n): int => (int) $n + 1);
            }
        } catch (CdnError $e) {
            $this->failed($d, $e->errorCode, $e->getMessage());

            return false;
        }

        return true;
    }

    private function failed(SiteDomain $d, string $code, string $why): void
    {
        DomainEvent::log($d, 'cdn.purge_failed', $why, null, null, null, $code);
        $this->notices->platform($d->simulated(), 'purge:'.$d->id.':'.now()->toDateString(), '官网 CDN 缓存没清掉', $d->display.' 的旧页面可能还能看到一会儿：'.$why, $d);
    }

    /**
     * 企业撤回 / 平台下线 / 维护时域名还绑着：等官网机换上新清单（不再给旧文件）以后再清，不然节点会把旧页面又取回去。
     * 官网机同步状态读得到就等它跟上，最多等 10 分钟；读不到就按一分钟估。
     */
    public function closedSites(): void
    {
        $was = (array) $this->settings->runtime('site_state', []);
        $next = [];
        foreach (SiteDomain::query()->where(['driver' => $this->settings->driver(), 'status' => 'active'])->orderBy('id')->get()->groupBy('site_id') as $id => $domains) {
            $site = Site::query()->find($id);
            $live = $site !== null && $site->isLive();
            $r = (array) ($was[$id] ?? ['live' => $live]);
            if ($live) {
                $next[$id] = ['live' => true];

                continue;
            }
            if ($r['live'] ?? false) {
                $r = ['live' => false, 'at' => now()->timestamp, 'try' => now()->timestamp + 45, 'left' => 5];
            } elseif (($r['left'] ?? 0) > 0 && $r['try'] <= now()->timestamp && ($r['at'] <= now()->timestamp - 600 || $this->boxCaughtUp())) {
                $ok = true;
                foreach ($domains as $d) {
                    $scope = CdnResource::query()->where(['driver' => $d->driver, 'kind' => 'domain', 'domain_id' => $d->id])->value('scope');
                    $ok = $this->domain($d, CdnResource::query()->where(['driver' => $d->driver, 'kind' => 'server', 'scope' => $scope])->first()) && $ok;
                }
                $r = $ok ? ['live' => false] : ['left' => $r['left'] - 1, 'try' => now()->timestamp + 300] + $r;
            }
            $next[$id] = $r;
        }
        $next == $was || $this->settings->putRuntime('site_state', $next);
    }

    /** 官网机已经用上现在这份清单了吗。没有状态文件（没接官网机 / 开发服）当作跟上了 */
    private function boxCaughtUp(): bool
    {
        $read = static fn (string $p): array => is_file($p) && is_readable($p) ? (array) json_decode((string) file_get_contents($p), true) : [];
        $applied = $read((string) config('site_domain.box_status', ''))['applied_source_seq'] ?? null;

        return $applied === null || (int) $applied >= (int) ($read(OriginManifest::dir().'/manifest.json')['seq'] ?? 0);
    }
}
