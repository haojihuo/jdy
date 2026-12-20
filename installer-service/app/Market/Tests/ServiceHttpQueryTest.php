<?php

namespace App\Market\Tests;

use App\Market\Ports\HttpMessagePort;
use App\Market\Ports\PortContext;
use App\Market\Support\ServiceHttp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * K1：GET / DELETE 时 URL 上的查询串不能丢。
 * 线上打包系统 5 时 crontab 消息口收到的是不带 ?action= 的 GET（Guzzle 的 query 选项整个替换 URL 查询串），回 404「没有这个动作」，package_export 失败。
 */
final class ServiceHttpQueryTest extends MarketTestBase
{
    public function test_get_keeps_query_string_from_url(): void
    {
        config(['installer_market.services.crontab' => ['url' => 'http://crontab.test/web/jdy2_market.php', 'token' => 'tok-cron']]);
        Http::fake(['crontab.test/*' => Http::response(['code' => 'OK', 'message' => '', 'data' => ['messages' => [['id' => 9]]]])]);

        $rows = (new HttpMessagePort(new PortContext(1, 1, 7)))->listMessages(5);

        $this->assertSame([['id' => 9]], $rows);
        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $r->method() === 'GET' && ($q['action'] ?? null) === 'list' && ($q['system_id'] ?? null) === '5' && ($q['sendmanids_format'] ?? null) === 'kit'
                && $r->header('X-Market-Internal-Token') === ['tok-cron'];
        });
    }

    public function test_get_merges_url_query_with_explicit_params(): void
    {
        Http::fake(['svc.test/*' => Http::response(['code' => 'OK', 'data' => ['ok' => 1]])]);

        ServiceHttp::send('ai', 'GET', 'http://svc.test/api/v1/internal/tools/3/export?purpose=mirror&a=url', [], ['a' => 'body', 'b' => '2']);

        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return str_starts_with($r->url(), 'http://svc.test/api/v1/internal/tools/3/export?') && $q === ['a' => 'body', 'b' => '2', 'purpose' => 'mirror'];
        });
    }
}
