<?php

namespace Tests\Feature;

use App\Models\WebOfficeToken;
use App\Models\WebOfficeUpload;
use App\WebOffice\DocxFooterGuard;
use App\WebOffice\FetchUrlGuard;
use App\WebOffice\WpsSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * 2026-12 审计修复的回归：网关内部口令（Z-006 / Z-090）、按地址登记（Z-055）、
 * 删除 / 可编辑 / 只读权限（Z-056）、回调签名（Z-161）、清理与限流与解压上限（Z-162）。
 */
class HardeningTest extends TestCase
{
    use RefreshDatabase;

    private const DOCX = "PK\x03\x04fake-docx";

    private const GW_TOKEN = 'test-only-gateway-token';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->app->bind(FetchUrlGuard::class, fn (): FetchUrlGuard => new FetchUrlGuard(
            (string) config('weboffice.gateway_url'),
            (array) config('weboffice.fetch_allow_hosts'),
            fn (string $host): array => ['93.184.216.34'],
        ));
    }

    private function as(int $userId, array $extra = [], int $companyId = 7): array
    {
        return ['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId] + $extra;
    }

    private function register(int $userId = 42, array $fields = [], array $headers = []): array
    {
        $res = $this->call('POST', '/api/v1/weboffice/documents', $fields, [], ['file' => UploadedFile::fake()->createWithContent('a.docx', self::DOCX)],
            $this->transformHeadersToServerVars($this->as($userId, $headers) + ['Accept' => 'application/json']));
        $this->assertSame(201, $res->status(), $res->getContent());

        return $res->json('data');
    }

    private function wps(string $method, string $uri, string $token, string $body = '', array $override = []): TestResponse
    {
        $signer = new WpsSignature(config('weboffice.app_id'), config('weboffice.app_secret'));
        $contentType = $body === '' ? '' : 'application/json';
        $date = gmdate('D, d M Y H:i:s').' GMT';
        $md5 = WpsSignature::contentMd5($body, (string) parse_url($uri, PHP_URL_PATH));
        $headers = $override + [
            'Date' => $date,
            'Content-Md5' => $md5,
            'Authorization' => $signer->sign($md5, $contentType, $date),
            'X-App-Id' => config('weboffice.app_id'),
            'X-WebOffice-Token' => $token,
        ];
        $headers = array_filter($headers, fn ($v) => $v !== null);
        if ($contentType !== '') {
            $headers['Content-Type'] = $contentType;
        }

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    // ------------------------------------------------------------ 网关内部口令

    public function test_gateway_token_not_enforced_by_default(): void
    {
        // 开关关着：不带口令、带错口令都照常处理（只记日志），方便先于网关上线
        $this->getJson('/api/v1/weboffice/config', $this->as(1))->assertOk();
        $this->getJson('/api/v1/weboffice/config', $this->as(1, ['X-Gateway-Internal-Token' => 'wrong']))->assertOk();
    }

    public function test_gateway_token_enforced(): void
    {
        config(['weboffice.gateway_token_enforce' => true]);
        $this->getJson('/api/v1/weboffice/config', $this->as(1))->assertStatus(401)->assertJsonPath('code', 'GATEWAY_TOKEN_INVALID');
        $this->getJson('/api/v1/weboffice/config', $this->as(1, ['X-Gateway-Internal-Token' => 'wrong']))->assertStatus(401);
        $this->getJson('/api/v1/weboffice/config', $this->as(1, ['X-Gateway-Internal-Token' => self::GW_TOKEN]))->assertOk();
        // 口令对但没有租户上下文，仍然 401
        $this->getJson('/api/v1/weboffice/config', ['X-Gateway-Internal-Token' => self::GW_TOKEN])->assertStatus(401)->assertJsonPath('code', 'MISSING_AUTH_CONTEXT');

        // 本服务没配口令 + 开关打开：一律拒绝，不能因为「没配」就放行（空串对空串也不行）
        config(['weboffice.gateway_token' => '']);
        $this->getJson('/api/v1/weboffice/config', $this->as(1))->assertStatus(401);
        $this->getJson('/api/v1/weboffice/config', $this->as(1, ['X-Gateway-Internal-Token' => '']))->assertStatus(401);
    }

    // ------------------------------------------------------------ 删除 / 可编辑 / 只读

    public function test_delete_only_by_creator_or_verified_admin(): void
    {
        config(['weboffice.access_mode' => 'log']); // 旧规则只在应急档里还在；默认档见 DocumentAccessTest
        $doc = $this->register(42);
        $url = '/api/v1/weboffice/documents/'.$doc['file_id'];

        // 同企业的其他成员删不了
        $this->deleteJson($url, [], $this->as(43))->assertStatus(403);
        // 没带对口令时，自称管理员不算数
        $this->deleteJson($url, [], $this->as(43, ['X-User-Is-Admin' => '1']))->assertStatus(403);
        $this->deleteJson($url, [], $this->as(43, ['X-User-Is-Admin' => '1', 'X-Gateway-Internal-Token' => 'wrong']))->assertStatus(403);
        // 口令校验通过的管理员可以
        $this->deleteJson($url, [], $this->as(43, ['X-User-Is-Admin' => '1', 'X-Gateway-Internal-Token' => self::GW_TOKEN]))->assertOk();

        // 创建者自己可以
        $mine = $this->register(42);
        $this->deleteJson('/api/v1/weboffice/documents/'.$mine['file_id'], [], $this->as(42))->assertOk();
    }

    public function test_editable_is_decided_by_server(): void
    {
        config(['weboffice.access_mode' => 'log']); // 旧规则只在应急档里还在；默认档见 DocumentAccessTest
        $doc = $this->register(42);
        $url = '/api/v1/weboffice/documents/'.$doc['file_id'].'/token';

        // 默认策略 company：同企业成员可编辑（与修复前一致），但请求体只能往下调
        $this->postJson($url, [], $this->as(43))->assertOk()->assertJsonPath('data.token.can_edit', true);
        $this->postJson($url, ['editable' => false], $this->as(43))->assertOk()->assertJsonPath('data.token.can_edit', false);
        $this->postJson($url, ['editable' => false], $this->as(42))->assertOk()->assertJsonPath('data.token.can_edit', false);

        // 策略 creator：其他成员要了也不给，创建者和验过口令的管理员照常
        config(['weboffice.edit_policy' => 'creator']);
        $this->postJson($url, ['editable' => true], $this->as(43))->assertOk()->assertJsonPath('data.token.can_edit', false);
        $this->postJson($url, [], $this->as(43, ['X-User-Is-Admin' => '1']))->assertOk()->assertJsonPath('data.token.can_edit', false);
        $this->postJson($url, [], $this->as(43, ['X-User-Is-Admin' => '1', 'X-Gateway-Internal-Token' => self::GW_TOKEN]))->assertOk()->assertJsonPath('data.token.can_edit', true);
        $this->postJson($url, [], $this->as(42))->assertOk()->assertJsonPath('data.token.can_edit', true);
    }

    public function test_dedupe_key_cannot_bypass_creator_only_editing(): void
    {
        config(['weboffice.access_mode' => 'log']); // 旧规则只在应急档里还在；默认档见 DocumentAccessTest
        // 复核 R2-21：列表会返回 dedupe_key，别的成员带同一个 key 重新上传，不能给别人的文档叠新版本
        $doc = $this->register(42, ['key' => 'report-1', 'source_rev' => 'v1']);
        $this->assertSame(1, $doc['version']);

        config(['weboffice.edit_policy' => 'creator']);
        $other = $this->register(43, ['key' => 'report-1', 'source_rev' => 'v2-by-someone-else']);
        $this->assertSame($doc['file_id'], $other['file_id']);
        $this->assertSame(1, $other['version'], '非创建者不能借 key 叠新版本');
        $this->assertFalse($other['token']['can_edit']);

        // 创建者本人、验过口令的管理员照常可以更新
        $this->assertSame(2, $this->register(42, ['key' => 'report-1', 'source_rev' => 'v2'])['version']);
        $this->assertSame(3, $this->register(43, ['key' => 'report-1', 'source_rev' => 'v3'], ['X-User-Is-Admin' => '1', 'X-Gateway-Internal-Token' => self::GW_TOKEN])['version']);

        // 默认策略（同企业可编辑）下行为不变
        config(['weboffice.edit_policy' => 'company']);
        $this->assertSame(4, $this->register(43, ['key' => 'report-1', 'source_rev' => 'v4'])['version']);
    }

    public function test_readonly_token_cannot_export(): void
    {
        config(['weboffice.access_mode' => 'log']); // 旧规则只在应急档里还在；默认档见 DocumentAccessTest
        $doc = $this->register(42);
        $fid = $doc['file_id'];
        $ro = $this->postJson("/api/v1/weboffice/documents/{$fid}/token", ['editable' => false], $this->as(43))->json('data.token.token');

        $this->wps('GET', "/v3/3rd/files/{$fid}/permission", $ro)->assertOk()
            ->assertJsonPath('data.read', 1)->assertJsonPath('data.update', 0)
            ->assertJsonPath('data.download', 0)->assertJsonPath('data.copy', 0)->assertJsonPath('data.print', 0);
        // 可编辑 token 不受影响
        $this->wps('GET', "/v3/3rd/files/{$fid}/permission", $doc['token']['token'])->assertOk()
            ->assertJsonPath('data.download', 1)->assertJsonPath('data.copy', 1)->assertJsonPath('data.print', 1);

        config(['weboffice.readonly_export' => true]);
        $this->wps('GET', "/v3/3rd/files/{$fid}/permission", $ro)->assertJsonPath('data.download', 1)->assertJsonPath('data.print', 1);
    }

    // ------------------------------------------------------------ 按地址登记

    public function test_url_registration_is_restricted(): void
    {
        Http::fake([
            'gateway.test/storage/*' => Http::response(self::DOCX, 200),
            'gateway.test/api/v1/oss/*' => Http::response('{"code":0,"data":{"secret":"x"}}', 200),
            'files.test/redirect.docx' => Http::response('', 302, ['Location' => 'http://127.0.0.1:9213/']),
            'files.test/*' => Http::response(self::DOCX, 200),
            '*' => Http::response('should not be requested', 200),
        ]);
        $post = fn (array $body, array $headers = []) => $this->postJson('/api/v1/weboffice/documents', $body, $this->as(42, $headers));

        // 相对路径：只认两个前缀
        $post(['url' => '/storage/7/a.docx'])->assertCreated();
        $post(['url' => '/api/v1/users/1', 'name' => 'a.txt'])->assertStatus(422);
        $post(['url' => '/storage/../api/v1/users/1', 'name' => 'a.txt'])->assertStatus(422);
        $post(['url' => '/storage/%2e%2e/api/v1/users', 'name' => 'a.txt'])->assertStatus(422);
        // 网关主机、本机端口不再自动放行
        $post(['url' => 'http://gateway.test/api/v1/users/1', 'name' => 'a.txt'])->assertStatus(422);
        $post(['url' => 'http://127.0.0.1:9213/api/v1/ai/internal/usage', 'name' => 'a.txt'])->assertStatus(422);
        // 白名单主机的其它端口不行
        $post(['url' => 'http://files.test:8081/a.docx'])->assertStatus(422);
        // 内容不是这个类型的文件：接口回包起名叫 .txt / .docx 都登记不进来
        $post(['url' => '/api/v1/oss/files/1', 'name' => 'a.txt'])->assertStatus(422);
        $post(['url' => '/api/v1/oss/files/1', 'name' => 'a.docx'])->assertStatus(422);
        // 重定向不跟
        $post(['url' => 'http://files.test/redirect.docx'])->assertStatus(422);

        // Authorization 只带给网关，不带给外部主机
        $post(['url' => '/storage/7/b.docx'], ['Authorization' => 'Bearer user-token'])->assertCreated();
        $post(['url' => 'http://files.test/c.docx'], ['Authorization' => 'Bearer user-token'])->assertCreated();
        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'gateway.test/storage/7/b.docx') && $r->hasHeader('Authorization', 'Bearer user-token'));
        Http::assertSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'files.test/c.docx') && ! $r->hasHeader('Authorization'));
        // 被拒绝的地址一条都没发出去
        Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'users') || str_contains($r->url(), '127.0.0.1') || str_contains($r->url(), ':8081'));
    }

    public function test_url_resolving_to_internal_address_is_rejected(): void
    {
        $this->app->bind(FetchUrlGuard::class, fn (): FetchUrlGuard => new FetchUrlGuard('http://gateway.test', ['files.test'], fn (string $host): array => ['127.0.0.1']));
        Http::fake(['*' => Http::response(self::DOCX, 200)]);

        $this->postJson('/api/v1/weboffice/documents', ['url' => 'http://files.test/a.docx'], $this->as(42))->assertStatus(422);
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------ 回调签名

    public function test_signature_no_longer_accepts_empty_string_md5_or_missing_app_id(): void
    {
        $doc = $this->register();
        $fid = $doc['file_id'];
        $token = $doc['token']['token'];
        $signer = new WpsSignature(config('weboffice.app_id'), config('weboffice.app_secret'));
        $date = gmdate('D, d M Y H:i:s').' GMT';

        // 对空串签名的请求以前可以用在任何路径上
        $md5 = md5('');
        $this->wps('GET', "/v3/3rd/files/{$fid}", $token, '', ['Date' => $date, 'Content-Md5' => $md5, 'Authorization' => $signer->sign($md5, '', $date)])
            ->assertStatus(401)->assertJsonPath('message', 'signature invalid: content_md5_mismatch');
        // 不带 Content-Md5 头也一样对不上
        $this->wps('GET', "/v3/3rd/files/{$fid}", $token, '', ['Date' => $date, 'Content-Md5' => null, 'Authorization' => $signer->sign($md5, '', $date)])->assertStatus(401);

        // 不带 X-App-Id：默认拒绝；开关关掉后退回「有才比」
        $this->wps('GET', "/v3/3rd/files/{$fid}", $token, '', ['X-App-Id' => null])->assertStatus(401)->assertJsonPath('message', 'signature invalid: x_app_id_missing');
        $this->wps('GET', "/v3/3rd/files/{$fid}", $token, '', ['X-App-Id' => 'OTHER'])->assertStatus(401);
        config(['weboffice.require_app_id_header' => false]);
        $this->wps('GET', "/v3/3rd/files/{$fid}", $token, '', ['X-App-Id' => null])->assertOk();
    }

    public function test_replay_guard_rejects_reused_write_signature(): void
    {
        config(['weboffice.replay_guard' => 'write']);
        $a = $this->register();
        $b = $this->register();
        $signer = new WpsSignature(config('weboffice.app_id'), config('weboffice.app_secret'));
        $body = '{"name":"新名字.docx"}';
        $date = gmdate('D, d M Y H:i:s').' GMT';
        $fixed = ['Date' => $date, 'Content-Md5' => md5($body), 'Authorization' => $signer->sign(md5($body), 'application/json', $date)];

        $this->wps('PUT', "/v3/3rd/files/{$a['file_id']}/name", $a['token']['token'], $body, $fixed)->assertOk();
        // 同一条签名挪到另一份文档上（签名不含路径和 token，以前能过）
        $this->wps('PUT', "/v3/3rd/files/{$b['file_id']}/name", $b['token']['token'], $body, $fixed)
            ->assertStatus(401)->assertJsonPath('message', 'signature invalid: replayed');

        // GET 不去重：同一秒内对同一地址连发是正常的
        $this->wps('GET', "/v3/3rd/files/{$a['file_id']}", $a['token']['token'])->assertOk();
        $this->wps('GET', "/v3/3rd/files/{$a['file_id']}", $a['token']['token'])->assertOk();

        // 签名本身不对的请求不占去重名额（否则攻击者能抢先把合法请求的键占掉）—— 这里验证失败的先到，合法的后到仍然通过
        $body2 = '{"name":"再改.docx"}';
        $fixed2 = ['Date' => $date, 'Content-Md5' => md5($body2), 'Authorization' => $signer->sign(md5($body2), 'application/json', $date)];
        $this->wps('PUT', "/v3/3rd/files/{$a['file_id']}/name", $a['token']['token'], $body2, ['X-App-Id' => 'OTHER'] + $fixed2)->assertStatus(401);
        $this->wps('PUT', "/v3/3rd/files/{$a['file_id']}/name", $a['token']['token'], $body2, $fixed2)->assertOk();
    }

    // ------------------------------------------------------------ 清理 / 限流 / 解压上限

    public function test_purge_command(): void
    {
        $doc = $this->register(42);
        $fid = $doc['file_id'];
        $mk = fn (int $user, $expires) => WebOfficeToken::query()->create(['token' => 't'.uniqid('', true), 'file_id' => $fid, 'company_id' => 7, 'user_id' => $user, 'can_edit' => false, 'expires_at' => $expires])->id;
        $oldA = $mk(50, now()->subDays(30));
        $oldB = $mk(50, now()->subDays(20));   // 50 号用户最新的一条：过期了也留着（回调要用它显示名字）
        $recent = $mk(51, now()->subDay());    // 过期没到保留期
        $live = $doc['token']['token'];

        $disk = Storage::disk('local');
        $slot = function (string $status, $expires, bool $withFile) use ($fid, $disk): WebOfficeUpload {
            $id = 'u'.bin2hex(random_bytes(8));
            $path = $withFile ? "weboffice/7/{$fid}/pending-{$id}" : null;
            if ($path !== null) {
                $disk->put($path, 'bytes');
            }

            return WebOfficeUpload::query()->create(['upload_id' => $id, 'file_id' => $fid, 'user_id' => 42, 'path' => $path, 'status' => $status, 'expires_at' => $expires]);
        };
        $stale = $slot(WebOfficeUpload::RECEIVED, now()->subHours(3), true);
        $stalePending = $slot(WebOfficeUpload::PENDING, now()->subHours(3), false);
        $open = $slot(WebOfficeUpload::RECEIVED, now()->addMinutes(10), true);
        $doneRecent = $slot(WebOfficeUpload::COMPLETED, now()->subHours(3), false);

        $this->artisan('weboffice:purge', ['--dry-run' => true])->assertSuccessful();
        $this->assertNotNull(WebOfficeToken::query()->find($oldA), 'dry-run 不删');

        $this->artisan('weboffice:purge')->assertSuccessful();
        $this->assertNull(WebOfficeToken::query()->find($oldA));
        $this->assertNotNull(WebOfficeToken::query()->find($oldB));
        $this->assertNotNull(WebOfficeToken::query()->find($recent));
        $this->assertSame(1, WebOfficeToken::query()->where('token', $live)->count());

        $this->assertNull(WebOfficeUpload::query()->find($stale->id));
        $disk->assertMissing($stale->path);
        $this->assertNull(WebOfficeUpload::query()->find($stalePending->id));
        $this->assertNotNull(WebOfficeUpload::query()->find($open->id));
        $disk->assertExists($open->path);
        $this->assertNotNull(WebOfficeUpload::query()->find($doneRecent->id), '刚完成的槽留 1 天');
        // 正式版本文件不受影响
        $disk->assertExists("weboffice/7/{$fid}/v1.docx");
    }

    public function test_token_endpoint_is_throttled_per_user(): void
    {
        config(['weboffice.access_mode' => 'log']); // 这里只测额度和限流，用同企业共用文档最省事；谁能看见 DocumentAccessTest
        config(['weboffice.rate_write_per_minute' => 3]);
        $doc = $this->register(42);   // 占掉 42 号用户的 1 次
        $url = '/api/v1/weboffice/documents/'.$doc['file_id'].'/token';

        $this->postJson($url, [], $this->as(42))->assertOk();
        $this->postJson($url, [], $this->as(42))->assertOk();
        $this->postJson($url, [], $this->as(42))->assertStatus(429);
        // 别的用户不受影响
        $this->postJson($url, [], $this->as(43))->assertOk();
    }

    public function test_docx_unzip_size_limit(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wobomb');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', str_repeat('A', 3 * 1024 * 1024));   // 压缩后只有几 KB
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $this->assertLessThan(100 * 1024, strlen($bytes));

        // 上限 2MB：声明的解压后大小 3MB，打开时就拒绝，不会去读内容
        try {
            (new DocxFooterGuard(2))->hasFooters($bytes);
            $this->fail('超过解压上限应当抛异常');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('大小上限', $e->getMessage());
        }
        // 上限够大：过了大小检查，走到正常的解析（这个包不是完整的 docx，报的是另一个错）
        try {
            (new DocxFooterGuard(200))->hasFooters($bytes);
            $this->fail('不完整的 docx 应当抛异常');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('大小上限', $e->getMessage());
        }
        // 容器里的实例按配置取上限
        config(['weboffice.max_unzip_mb' => 2]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('大小上限');
        app(DocxFooterGuard::class)->hasFooters($bytes);
    }
}
