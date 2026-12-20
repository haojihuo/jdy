<?php

namespace Tests\Feature\SitePartnerKit;

use App\SitePartnerKit\Package\KitBuild;
use App\SitePartnerKit\Package\KitBuilder;
use App\SitePartnerKit\Package\KitIssues;
use App\SitePartnerKit\Package\PackageReader;
use App\SitePartnerKit\SitePartnerKitServiceProvider;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Q2 测试公共：示例包、内部口令头、假 partner / market。
 * 服务商：企业 70 → partner 7（ACTIVE）、企业 80 → partner 8（ACTIVE）、企业 90 → partner 9（SUSPENDED）、企业 101 不是服务商。
 */
trait KitSupport
{
    protected string $kitRoot = '';

    /** @var list<array> 收到的 market 提交 */
    protected array $marketCalls = [];

    protected bool $marketUp = true;

    /** Q1 submit 回包里的 status（IN_REVIEW / NEEDS_LISTING / RELEASED / REJECTED） */
    protected string $marketStatus = 'IN_REVIEW';

    protected function setUpKit(): void
    {
        if (! app()->providerIsLoaded(SitePartnerKitServiceProvider::class)) {
            app()->register(SitePartnerKitServiceProvider::class);
        }
        $this->kitRoot = sys_get_temp_dir().'/jdy2-q2-kit-'.bin2hex(random_bytes(5));
        @mkdir($this->kitRoot, 0775, true);
        config([
            'site_kit.enabled' => true,
            'site_kit.storage_root' => $this->kitRoot,
            'site_kit.internal_token' => 'tok-internal',
            'site_kit.partner_url' => 'http://partner.test',
            'site_kit.partner_token' => 'tok-partner',
            'site_kit.market_url' => 'http://market.test',
            'site_kit.market_token' => 'tok-market',
            'site_kit.partner_cache_seconds' => 0,
        ]);
        Cache::flush();
        $this->marketCalls = [];
        Http::fake([
            'partner.test/*' => function (HttpRequest $r) {
                if ($r->header('X-Partner-Internal-Token') !== ['tok-partner']) {
                    return Http::response(['code' => 'PARTNER_FORBIDDEN'], 403);
                }
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                $map = [70 => [7, 'ACTIVE'], 80 => [8, 'ACTIVE'], 90 => [9, 'SUSPENDED']];
                $cid = (int) ($q['company_id'] ?? 0);
                if (! isset($map[$cid])) {
                    return Http::response(['code' => 'PARTNER_NOT_FOUND', 'message' => '当前企业不是合作伙伴'], 404);
                }

                return Http::response(['code' => 'OK', 'data' => ['subject_id' => $map[$cid][0], 'company_id' => $cid, 'name' => '服务商'.$map[$cid][0], 'status_summary' => $map[$cid][1]]]);
            },
            'market.test/*' => function (HttpRequest $r) {
                if (! $this->marketUp) {
                    return Http::response('down', 502);
                }
                if (str_contains($r->url(), '/site-items/kit-status')) {
                    parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                    $out = [];
                    foreach (explode(',', (string) ($q['kit_version_ids'] ?? '')) as $id) {
                        $out[$id] = ['product_id' => 555, 'product_code' => 'P555', 'version_id' => 77, 'status' => 'review', 'review_status' => 'PENDING', 'product_status' => 'DRAFT', 'reason' => null, 'token' => 'must-not-leak'];
                    }

                    return Http::response(['code' => 'OK', 'data' => $out]);
                }
                $this->marketCalls[] = ['headers' => $r->headers(), 'body' => $r->data()];
                $needs = $this->marketStatus === 'NEEDS_LISTING';

                // 形状按 product/site-handoff/Q1.md §2「Q2 提交」
                return Http::response(['code' => 'OK', 'data' => [
                    'product_id' => 555, 'product_code' => 'P555', 'version_id' => 77, 'review_id' => $needs ? null : 66,
                    'installed_key' => $r->data()['installed_key'] ?? null, 'created' => true, 'status' => $this->marketStatus,
                    'blocked' => $needs ? [['code' => 'NO_SCREENSHOTS', 'message' => '商品还没有截图'], ['code' => 'NO_PRICE', 'message' => '还没设置价格']] : [],
                ]]);
            },
        ]);
    }

    protected function tearDownKit(): void
    {
        if ($this->kitRoot !== '' && str_starts_with($this->kitRoot, sys_get_temp_dir()) && is_dir($this->kitRoot)) {
            exec('rm -rf '.escapeshellarg($this->kitRoot));
        }
    }

    /** @return array<string, string> 示例包（与 product/site-handoff/Q2-example 相同） */
    protected function example(string $kind = 'section'): array
    {
        $dir = app_path('SitePartnerKit/Starter/example-'.$kind);
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $out[str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($dir) + 1))] = (string) file_get_contents($f->getPathname());
        }
        ksort($out);

        return $out;
    }

    /** 只有一个变体模板的最小区块包，模板 / CSS 可替换 */
    protected function mini(string $template, string $css = '.x{color:red}', array $manifest = [], ?array $schema = null, ?array $fixture = null): array
    {
        $files = $this->example('section');
        $m = json_decode($files['manifest.json'], true);
        $m['variants'] = [['key' => 'v', 'name' => '变体']];
        $m['behaviors'] = [];
        $m = array_merge($m, $manifest);
        $files['manifest.json'] = json_encode($m, JSON_UNESCAPED_UNICODE);
        unset($files['templates/slides.mustache'], $files['templates/split.mustache']);
        $files['templates/v.mustache'] = $template;
        $files['style.css'] = $css;
        if ($schema !== null) {
            $files['schema.json'] = json_encode($schema, JSON_UNESCAPED_UNICODE);
        }
        if ($fixture !== null) {
            $files['fixture.json'] = json_encode($fixture, JSON_UNESCAPED_UNICODE);
        }

        return $files;
    }

    protected function build(array $files, ?KitIssues &$issues = null, int $partner = 7, int $seq = 0, string $target = 'install'): KitBuild
    {
        $issues = new KitIssues;

        return KitBuilder::build($files, $issues, $partner, $seq, $target);
    }

    /** @return list<string> */
    protected function codes(array $files): array
    {
        $this->build($files, $issues);

        return $issues->codes();
    }

    protected function internalHeaders(array $extra = []): array
    {
        return $extra + ['X-Internal-Service-Token' => 'tok-internal', 'X-Service-Name' => 'market-service', 'Accept' => 'application/json'];
    }

    protected function zipB64(array $files): string
    {
        return base64_encode(PackageReader::toZip($files));
    }
}
