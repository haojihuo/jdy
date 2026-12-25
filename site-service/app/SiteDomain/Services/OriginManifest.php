<?php

namespace App\SiteDomain\Services;

use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Publish\PublishFs;
use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\SiteDomain;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** 写给官网机的清单（官网机约定.md）：manifest.json、egress.json。先写临时文件再 rename；内容没变不重写。 */
class OriginManifest
{
    public function __construct(private readonly CdnSettings $settings, private readonly Egress $egress, private readonly PublishFs $fs) {}

    public static function dir(): string
    {
        $d = (string) config('site_domain.origin_dir', '');

        return rtrim($d !== '' ? $d : storage_path('app/site-origin'), '/');
    }

    /** 留言 / 统计转发的签名密钥：每站一把，由 APP_KEY 派生，不入库 */
    public static function forwardKey(Site $site): string
    {
        return hash_hmac('sha256', 'site-origin-forward:v1:'.$site->id.':'.$site->public_key, (string) config('app.key'));
    }

    public function write(): bool
    {
        $lock = Cache::lock('sitedom:manifest', 60);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            Log::warning('site.origin.manifest_busy');   // 有人正在写；下一分钟会补上

            return false;
        }
        try {
            $sim = $this->settings->simulated();
            $a = $this->put('manifest.json', $this->build($sim), 'generated_at');
            $b = $this->put('egress.json', ['version' => 1, 'simulated' => $sim, 'ips' => $this->egress->effective()], 'updated_at');

            return $a || $b;
        } finally {
            $lock->release();
        }
    }

    private function build(bool $sim): array
    {
        $driver = $this->settings->driver();
        $header = $this->settings->authMode($driver);
        $servers = CdnResource::query()->where(['driver' => $driver, 'kind' => 'server'])->get()->keyBy('scope');
        $scopes = CdnResource::query()->where(['driver' => $driver, 'kind' => 'domain'])->whereNotNull('domain_id')->pluck('scope', 'domain_id');
        $sites = [];
        foreach (SiteDomain::query()->where('driver', $driver)->whereIn('status', SiteDomain::SERVED)->orderBy('id')->get()->groupBy('site_id') as $siteId => $domains) {
            $site = Site::query()->find($siteId);
            if ($site === null) {
                continue;
            }
            $primary = $domains->first(static fn (SiteDomain $d): bool => $d->is_primary && $d->status === 'active');
            $keys = [];
            foreach ($domains as $d) {
                $srv = $servers[$scopes[$d->id] ?? ''] ?? null;
                if ($srv !== null) {
                    array_push($keys, $srv->secret_enc, $srv->secret_prev_enc);
                }
            }
            $keys = array_values(array_unique(array_filter($keys)));
            if ($keys === [] && $header === 'header_ip') {
                continue;   // 密钥还没生成，还没开始建 CDN
            }
            $sites[] = $this->content($site) + [
                'origin_auth' => $header, 'origin_keys' => $keys, 'forward_key' => self::forwardKey($site),
                'domains' => $domains->map(static fn (SiteDomain $d): array => ['host' => $d->domain, 'primary' => $primary !== null && $d->is($primary),
                    'redirect_to' => $primary !== null && ! $d->is($primary) && $d->status === 'active' ? $primary->domain : null])->values()->all(),
            ];
        }
        $base = (string) config('site_domain.forward_base', '');

        return ['version' => 1, 'simulated' => $sim, 'publish_root' => $this->fs->root(), 'origin_key_header' => 'X-Jdy-Origin-Key', 'host_header' => 'X-Jdy-Site-Host', 'host_mode' => $this->settings->data()['host_mode'],
            'forward' => ['base_url' => $base !== '' ? $base : rtrim((string) config('site.public_base', ''), '/'), 'leads_path' => '/site-api/v1/origin/leads', 'visit_path' => '/site-api/v1/origin/visit'],
            'sites' => $sites];
    }

    private function content(Site $site): array
    {
        $dir = $site->isLive() ? $this->fs->currentVersionDir($site->id) : null;
        $out = ['site_id' => $site->id, 'public_key' => $site->public_key, 'state' => $dir !== null ? 'live' : ($site->maintenance && ! $site->offline && $site->status === 'published' ? 'maintenance' : 'closed'),
            'version' => null, 'dir' => null, 'media_dir' => null, 'library_files' => [], 'content_seq' => null];
        if ($dir === null) {
            return $out;
        }
        $max = 0;
        $lib = [];
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isFile() && ! $f->isLink()) {
                $max = max($max, $f->getMTime());
                $files[] = $f->getPathname();
            }
        }
        sort($files);
        // 同一秒内多次改动 mtime 分不出来，加上大小和文件名
        $sig = substr(sha1(implode("\n", array_map(static fn (string $p): string => $p.'|'.filesize($p).'|'.filemtime($p), $files))), 0, 10);
        $seq = basename($dir).'-'.$max.'-'.$sig;
        $lib = Cache::remember('sitedom:lib:'.$site->id.':'.$seq, 86400, static function () use ($files): array {
            $names = [];
            foreach ($files as $p) {
                if (preg_match('/\.(html|css|js)$/', $p) === 1 && preg_match_all('#/site-library/([a-z0-9][a-z0-9-]{0,150}\.[a-f0-9]{1,64}\.webp)#', (string) file_get_contents($p), $m) > 0) {
                    foreach ($m[1] as $n) {
                        $names[$n] = true;
                    }
                }
            }
            $names = array_map('strval', array_keys($names));
            sort($names);

            return $names;
        });
        $v = SiteVersion::query()->find($site->published_version_id);

        return ['version' => $v !== null ? (int) $v->version : null, 'dir' => $site->id.'/'.basename($dir), 'media_dir' => $site->id.'/media', 'library_files' => $lib, 'content_seq' => $seq] + $out;
    }

    private function put(string $name, array $body, string $timeKey): bool
    {
        $dir = self::dir();
        File::ensureDirectoryExists($dir, 0750);
        $path = $dir.'/'.$name;
        $old = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (is_file($path) && ! is_array($old)) {
            Log::error('site.origin.manifest_corrupt', ['file' => $name]);
        }
        $cmp = is_array($old) ? array_diff_key($old, ['seq' => 1, $timeKey => 1]) : null;
        if ($cmp == $body) {
            return false;
        }
        // seq 只增不减；文件丢了也不能从头数（官网机会拒绝更小的），所以取时间戳和旧值里大的
        $seq = max((int) ($old['seq'] ?? 0) + 1, is_array($old) ? 0 : now()->timestamp);
        $json = json_encode(['version' => 1, 'seq' => $seq, $timeKey => now()->toIso8601String()] + $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $tmp = $dir.'/.'.$name.'.'.bin2hex(random_bytes(4));
        $um = umask(0027);
        try {
            if (@file_put_contents($tmp, $json) !== strlen($json) || ! @chmod($tmp, 0640) || ! @rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException('官网机清单写不进去');
            }
        } finally {
            umask($um);
        }

        return true;
    }
}
