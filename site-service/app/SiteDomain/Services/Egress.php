<?php

namespace App\SiteDomain\Services;

use App\SiteDomain\Cdn\CdnDriver;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Models\CdnResource;
use Illuminate\Support\Facades\Log;

/**
 * CDN 回源出口 IP 名单。拉失败或返回空 → 保留旧名单；新 IP 立即加，消失的 IP 再留 24 小时（先加后删）。
 * 名单为空时官网机拒绝所有回源。
 */
class Egress
{
    private const KEEP = 86400;

    public function __construct(private readonly CdnSettings $settings, private readonly CdnManager $cdn) {}

    /** 某个网站的出口 IP 并进名单，返回合并后的名单。 @throws CdnError */
    public function refreshServer(CdnDriver $driver, CdnResource $server): array
    {
        $ips = $driver->egressIps($server);
        if ($ips === []) {
            throw new CdnError('CDN_EGRESS_EMPTY', 'CDN 没有返回可用的回源出口 IP', true);
        }
        $now = now()->timestamp;
        $this->settings->putRuntime('egress', static function ($old) use ($driver, $ips, $now): array {
            $e = (array) $old;
            $list = array_filter((array) ($e[$driver->name()]['ips'] ?? []), static fn ($seen): bool => (int) $seen > $now - self::KEEP);
            foreach ($ips as $ip) {
                $list[$ip] = $now;
            }
            $e[$driver->name()] = ['ips' => $list, 'updated_at' => $now, 'error' => null];

            return $e;
        });

        return $this->current($driver->name());
    }

    /** 每小时：拉所有网站的 */
    public function refreshAll(): void
    {
        $name = $this->settings->driver();
        foreach (CdnResource::query()->where(['driver' => $name, 'kind' => 'server', 'status' => 'ready'])->get() as $s) {
            try {
                $this->refreshServer($this->cdn->driver($name), $s);
            } catch (CdnError $e) {
                Log::warning('site.cdn.egress_failed', ['code' => $e->errorCode]);
                $this->settings->putRuntime('egress', static function ($old) use ($name, $e): array {
                    $x = (array) $old;
                    $x[$name] = ['error' => $e->getMessage()] + (array) ($x[$name] ?? []);

                    return $x;
                });
            }
        }
    }

    /** @return list<string> 从 CDN 拉到的（不含手工补充） */
    public function current(?string $driver = null): array
    {
        $e = (array) ($this->settings->runtime('egress', [])[$driver ?? $this->settings->driver()] ?? []);
        $ips = array_map('strval', array_keys((array) ($e['ips'] ?? [])));
        sort($ips);

        return $ips;
    }

    /** @return list<string> 下发给官网机的 */
    public function effective(?string $driver = null): array
    {
        $driver ??= $this->settings->driver();
        $ips = array_values(array_unique([...$this->current($driver), ...($driver === 'fake' ? [] : $this->settings->data()['extra_egress_ips'])]));
        sort($ips);

        return $ips;
    }

    public function view(): array
    {
        $e = (array) ($this->settings->runtime('egress', [])[$this->settings->driver()] ?? []);
        $at = isset($e['updated_at']) ? (int) $e['updated_at'] : null;

        return ['ips' => $this->current(), 'extra' => $this->settings->data()['extra_egress_ips'], 'simulated' => $this->settings->simulated(),
            'updated_at' => $at !== null ? now()->setTimestamp($at)->toIso8601String() : null, 'stale' => $at === null || $at < now()->timestamp - 3 * 3600, 'error' => $e['error'] ?? null];
    }
}
