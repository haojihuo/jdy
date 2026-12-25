<?php

namespace App\SiteDomain\Services;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Publish\GuardResult;
use App\Site\Publish\PublishGuard;
use App\Site\Render\AssetBundle;
use App\Site\SiteService;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Support\DomainName;

/**
 * 绑在平台主域名下的官网（官方企业的）：和平台主站同属一个主域名，浏览器当成「自己人」，所以管得更严——
 * 合作伙伴的主题 / 区块里只要有平台以外的脚本就不能用。
 * 自填脚本和统计代码本来就管住了（ConfigValidator：统计只收 baidu / 51la + 编号，没有填脚本的地方），这里不重复。
 */
class PlatformSite implements PublishGuard
{
    public function __construct(private readonly SectionRegistry $sections, private readonly ThemeRegistry $themes, private readonly AssetBundle $bundle) {}

    /** 这个网站有没有绑平台主域名下的域名（没走完流程的也算） */
    public static function strict(Site $site): bool
    {
        $zone = (string) config('site_domain.platform_zone');

        return SiteDomain::query()->kept()->where('site_id', $site->id)->pluck('domain')->contains(static fn ($d): bool => DomainName::under((string) $d, [$zone]));
    }

    public function check(Site $site, array $config, SiteActor $actor): GuardResult
    {
        $bad = self::strict($site) ? $this->scripted($config) : [];

        return $bad === [] ? GuardResult::allow() : GuardResult::reject([self::text($bad)]);
    }

    /** 回滚、审核通过这两条路不走发布检查，单独拦 */
    public function assertVersion(Site $site, SiteVersion $v): void
    {
        self::strict($site) && $this->assertClean((array) $v->config);
    }

    /** 绑域名前：草稿、线上、等审核的版本都不能有 */
    public function assertSite(Site $site): void
    {
        $this->assertClean(app(SiteService::class)->config($site));
        foreach (SiteVersion::query()->where('site_id', $site->id)->whereIn('status', ['live', 'pending_review'])->get() as $v) {
            $this->assertClean((array) $v->config);
        }
    }

    private function assertClean(array $config): void
    {
        if (($bad = $this->scripted($config)) !== []) {
            throw new SiteException(422, 'SITE_PARTNER_SCRIPT', self::text($bad), ['items' => $bad]);
        }
    }

    /** @param  list<string>  $bad */
    private static function text(array $bad): string
    {
        return '平台主域名下的官网不能用带脚本的合作伙伴内容，请换掉：'.implode('、', array_slice($bad, 0, 5));
    }

    /** @return list<string> 带了平台以外脚本的合作伙伴主题、区块（名称） */
    public function scripted(array $config): array
    {
        $out = [];
        $key = (string) ($config['theme'] ?? '');
        $t = $key !== '' ? $this->themes->get($key) : null;
        if ($t !== null && self::partner($key, (string) ($t['owner'] ?? '')) && self::hasScript((string) $t['dir'])) {
            $out[] = '主题「'.($t['name'] ?? $key).'」';
        }
        foreach ($this->bundle->usedTypes($config) as $type) {
            $s = $this->sections->get((string) $type);
            if ($s !== null && self::partner((string) $type, (string) ($s['meta']['owner'] ?? '')) && self::hasScript((string) $s['dir'])) {
                $out[] = '区块「'.($s['title'] ?? $type).'」';
            }
        }

        return $out;
    }

    private static function partner(string $key, string $owner): bool
    {
        return str_starts_with($owner, 'partner:') || preg_match('/^pk\d+[_-]/', $key) === 1;
    }

    /** 平台给区块放的 kit.js 一字不差才不算；别的 .js，或模板里写了 script 标签，都算 */
    private static function hasScript(string $dir): bool
    {
        if (! is_dir($dir)) {
            return false;
        }
        $kit = (string) @file_get_contents(app_path('SitePartnerKit/Assets/kit.js'));
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $n = strtolower($f->getFilename());
            if (preg_match('/\.m?js$/', $n) === 1 && ($kit === '' || @file_get_contents($f->getPathname()) !== $kit)) {
                return true;
            }
            if (str_ends_with($n, '.php') && stripos((string) @file_get_contents($f->getPathname()), '<script') !== false) {
                return true;
            }
        }

        return false;
    }
}
