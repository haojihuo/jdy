<?php

namespace Tests\Modules\SiteItems;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ZipArchive;

/**
 * Q1 测试用：Q2 site-service Kit 假服务（validate / preview）+ 素材包构造。
 * kitMode：ok（通过）/ reject（Q2 判不过）/ missing（接口 404 → 桩）/ down（503）/ mobile_fail（预览手机渲染失败）
 */
trait SiteKitFakes
{
    protected string $kitMode = 'ok';

    /** @var list<array{path: string, body: array}> */
    protected array $kitCalls = [];

    /** Q2 冻结的版本包：kit_version_id => zip */
    protected array $kitPackages = [];

    /** 收到的 status 回写：[kit_version_id, body] */
    protected array $kitStatus = [];

    /** status 回写是否失败（模拟 Q2 暂时不可用） */
    protected bool $kitStatusDown = false;

    /** FD7：X-Kit-Sha256 按 Q2 真实口径给内容哈希（默认给 zip 字节哈希，兼容旧用例） */
    protected bool $kitContentSha = false;

    protected function fakeKit(): void
    {
        config(['market_site_items.site.url' => 'http://site.test', 'market_site_items.site.token' => 'test-site-kit-token', 'market_site_items.site.mode' => 'auto', 'market_site_items.disk' => 'local']);
        \Illuminate\Support\Facades\Storage::fake('local');
        Http::fake(function (Request $r) {
            if (! str_contains($r->url(), 'site.test')) {
                return null;
            }
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->kitCalls[] = ['path' => $path, 'body' => $r->data(), 'token' => $r->header('X-Internal-Service-Token')[0] ?? null];
            if ($this->kitMode === 'missing') {
                return Http::response(['code' => 'NOT_FOUND', 'message' => 'no route'], 404);
            }
            if ($this->kitMode === 'down') {
                return Http::response('bad gateway', 502);
            }
            if (preg_match('#/versions/(\d+)/package$#', $path, $m)) {
                $zip = $this->kitPackages[(int) $m[1]] ?? null;

                return $zip === null ? Http::response(['code' => 'NOT_FOUND'], 404)
                    : Http::response($zip, 200, ['Content-Type' => 'application/zip', 'X-Kit-Sha256' => $this->kitContentSha ? \App\Modules\SiteItems\Services\KitClient::contentHash($zip) : hash('sha256', $zip)]);
            }
            if (preg_match('#/versions/(\d+)/status$#', $path, $m)) {
                if ($this->kitStatusDown) {
                    return Http::response('bad gateway', 502);
                }
                $this->kitStatus[] = [(int) $m[1], $r->data()];

                return Http::response(['code' => 'OK', 'data' => ['id' => (int) $m[1], 'status' => $r['status']]]);
            }
            if (str_ends_with($path, '/validate')) {
                return $this->kitMode === 'reject'
                    ? Http::response(['code' => 'OK', 'data' => ['ok' => false, 'errors' => [['file' => 'templates/default.mustache', 'line' => 1, 'code' => 'unknown_var', 'message' => '模板用了 schema 里没有的字段']]]])
                    : Http::response(['code' => 'OK', 'data' => ['ok' => true, 'errors' => [], 'warnings' => []]]);
            }
            if (str_ends_with($path, '/preview')) {
                $items = [];
                foreach ((array) $r['themes'] as $t) {
                    foreach ((array) $r['devices'] as $d) {
                        $bad = $this->kitMode === 'mobile_fail' && $d === 'mobile';
                        $items[] = ['theme' => $t, 'device' => $d, 'ok' => ! $bad, 'url' => $bad ? null : '/site-preview/tok'.md5($t.$d).'/', 'error' => $bad ? 'overflow' : null];
                    }
                }

                return Http::response(['code' => 'OK', 'data' => ['items' => $items]]);
            }

            return Http::response(['code' => 'NOT_FOUND'], 404);
        });
    }

    protected static function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    }

    /** 合法的区块包；$override 覆盖 / 增加文件（值 null = 删掉） */
    protected static function sectionZip(array $override = [], array $manifest = []): string
    {
        $files = [
            'manifest.json' => json_encode($manifest + ['kind' => 'section', 'key' => 'promo_band', 'name' => '促销横幅', 'version' => '1.0.0', 'section_type' => 'promo_band',
                'format' => 1, 'variants' => [['key' => 'default', 'name' => '默认'], ['key' => 'split', 'name' => '分栏']], 'themes' => ['*'], 'screenshots' => ['screenshots/desktop.png', 'screenshots/mobile.png']], JSON_UNESCAPED_UNICODE),
            'schema.json' => json_encode(['type' => 'object', 'properties' => ['title' => ['type' => 'string', 'maxLength' => 40], 'items' => ['type' => 'array']]]),
            'fixture.json' => json_encode(['title' => '限时优惠', 'items' => [['text' => '一'], ['text' => '二']]], JSON_UNESCAPED_UNICODE),
            'templates/default.mustache' => '<div class="pb" data-jdy-carousel data-jdy-carousel-interval="5"><h2>{{title}}</h2>{{#items}}<span>{{text}}</span>{{/items}}{{^items}}<em>无</em>{{/items}}{{! 注释 }}</div>',
            'templates/split.mustache' => '<div class="pb pb--split" style="background:url(images/bg.png)"><h2>{{ title }}</h2></div>',
            'style.css' => '.pb{color:#333;background:url("images/bg.png") no-repeat}.pb--split{background-image:url(static:gallery/bg1.jpg)}',
            'images/bg.png' => self::png(),
            'screenshots/desktop.png' => self::png(),
            'screenshots/mobile.png' => self::png(),
        ];
        foreach ($override as $k => $v) {
            if ($v === null) {
                unset($files[$k]);
            } else {
                $files[$k] = $v;
            }
        }

        return self::zip($files);
    }

    protected static function zip(array $files): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'q1t');
        @unlink($tmp);
        $z = new ZipArchive;
        $z->open($tmp, ZipArchive::CREATE);
        foreach ($files as $name => $data) {
            $z->addFromString($name, $data);
        }
        $z->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }
}
