<?php

namespace Tests\Feature;

use App\Models\WebOfficeFile;
use App\Models\WebOfficeToken;
use App\WebOffice\FetchUrlGuard;
use App\WebOffice\WpsSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Unit\DocxFooterGuardTest;

/**
 * 全链路：业务侧登记文档 → 拿 token → 模拟 WPS 集群带签名回调（信息 / 下载地址 / 权限 / 用户）
 * → 拉直链 → 三阶段保存（prepare / address / PUT 直链 / complete）→ 版本 +1 → 历史版本 → 单阶段提交 → 重命名。
 */
class WebOfficeFlowTest extends TestCase
{
    use RefreshDatabase;

    private const DOCX = "PK\x03\x04fake-docx-bytes-v1";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // 测试域名解析不到：给地址校验注入一个假的解析结果（公网地址）
        $this->app->bind(FetchUrlGuard::class, fn (): FetchUrlGuard => new FetchUrlGuard(
            (string) config('weboffice.gateway_url'),
            (array) config('weboffice.fetch_allow_hosts'),
            fn (string $host): array => ['93.184.216.34'],
        ));
    }

    private function gateway(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42', 'X-User-Name' => rawurlencode('张三')];
    }

    /** 像 WPS 集群一样给请求签名（WPS-2） */
    private function wps(string $method, string $uri, string $token, array $json = [], array $extraHeaders = []): TestResponse
    {
        $signer = new WpsSignature(config('weboffice.app_id'), config('weboffice.app_secret'));
        $body = $json === [] ? '' : json_encode($json, JSON_UNESCAPED_UNICODE);
        $contentType = $body === '' ? '' : 'application/json';
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $date = gmdate('D, d M Y H:i:s').' GMT';
        $md5 = WpsSignature::contentMd5($body, $path);
        $headers = [
            'Date' => $date,
            'Content-Md5' => $md5,
            'Authorization' => $signer->sign($md5, $contentType, $date),
            'X-App-Id' => config('weboffice.app_id'),
            'X-WebOffice-Token' => $token,
            'X-Request-Id' => 'req-'.uniqid(),
        ] + $extraHeaders;
        if ($contentType !== '') {
            $headers['Content-Type'] = $contentType;
        }

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    private function register(string $name = '周报.docx', bool $editable = true, ?string $key = null): array
    {
        $file = UploadedFile::fake()->createWithContent($name, self::DOCX);
        $res = $this->call('POST', '/api/v1/weboffice/documents', array_filter(['editable' => $editable ? '1' : '0', 'key' => $key], fn ($v) => $v !== null), [], ['file' => $file],
            $this->transformHeadersToServerVars($this->gateway() + ['Accept' => 'application/json']));
        $this->assertSame(201, $res->status(), $res->getContent());

        return $res->json('data');
    }

    public function test_register_token_and_preview_callbacks(): void
    {
        $doc = $this->register();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9_]{0,46}$/', $doc['file_id']);
        $this->assertSame('w', $doc['office_type']);
        $this->assertSame('Writer', $doc['office_type_name']);
        $this->assertSame(1, $doc['version']);
        $this->assertSame(strlen(self::DOCX), $doc['size']);
        $this->assertTrue($doc['token']['can_edit']);
        Storage::disk('local')->assertExists('weboffice/7/'.$doc['file_id'].'/v1.docx');

        $fid = $doc['file_id'];
        $token = $doc['token']['token'];

        // 文件信息：字段名、类型按 WPS 文档
        $info = $this->wps('GET', "/v3/3rd/files/{$fid}", $token);
        $info->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.id', $fid)->assertJsonPath('data.name', '周报.docx')->assertJsonPath('data.version', 1)->assertJsonPath('data.creator_id', '42');
        $this->assertIsInt($info->json('data.create_time'));
        $this->assertIsInt($info->json('data.size'));

        // 下载地址：签名直链，WPS 不带任何鉴权就能拉到字节
        $dl = $this->wps('GET', "/v3/3rd/files/{$fid}/download", $token);
        $dl->assertOk()->assertJsonPath('data.digest_type', 'sha1')->assertJsonPath('data.digest', sha1(self::DOCX));
        $url = $dl->json('data.url');
        $this->assertStringStartsWith("http://wo.test/wps/files/{$fid}/content?", $url);
        $content = $this->get(substr($url, strlen('http://wo.test/wps')));
        $content->assertOk();
        $this->assertSame(self::DOCX, $content->getFile()->getContent());
        $this->assertStringContainsString('wordprocessingml', (string) $content->headers->get('Content-Type'));

        // 直链改参数 / 过期都不认
        $this->get(str_replace('v=1', 'v=2', substr($url, strlen('http://wo.test/wps'))))->assertStatus(403);

        // 权限：可编辑 token
        $this->wps('GET', "/v3/3rd/files/{$fid}/permission", $token)->assertOk()
            ->assertJsonPath('data.user_id', '42')->assertJsonPath('data.update', 1)->assertJsonPath('data.read', 1)->assertJsonPath('data.history', 1);

        // 用户信息：按传入 user_ids 顺序逐个返回，名字取自签 token 时的 X-User-Name
        $users = $this->wps('GET', '/v3/3rd/users?user_ids=42&user_ids=99', $token);
        $users->assertOk()->assertJsonPath('data.0.id', '42')->assertJsonPath('data.0.name', '张三')->assertJsonPath('data.1.id', '99')->assertJsonPath('data.1.name', '用户 99');

        // 水印
        $this->wps('GET', "/v3/3rd/files/{$fid}/watermark", $token)->assertOk()->assertJsonPath('data.type', 1);
    }

    public function test_readonly_token_cannot_save(): void
    {
        $doc = $this->register('表.xlsx', false);
        $this->assertSame('s', $doc['office_type']);
        $token = $doc['token']['token'];
        $fid = $doc['file_id'];

        $this->wps('GET', "/v3/3rd/files/{$fid}/permission", $token)->assertJsonPath('data.update', 0)->assertJsonPath('data.rename', 0);
        $this->wps('GET', "/v3/3rd/files/{$fid}/upload/prepare", $token)->assertStatus(403)->assertJsonPath('code', 403);
    }

    public function test_three_phase_save_creates_new_version(): void
    {
        $doc = $this->register();
        $fid = $doc['file_id'];
        $token = $doc['token']['token'];
        $v2 = "PK\x03\x04fake-docx-bytes-v2-longer";

        $this->wps('GET', "/v3/3rd/files/{$fid}/upload/prepare", $token)->assertOk()->assertJsonPath('data.digest_types.0', 'sha1');

        $req = ['name' => '周报.docx', 'size' => strlen($v2), 'digest' => ['sha1' => sha1($v2)], 'is_manual' => true, 'content_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
        $address = $this->wps('POST', "/v3/3rd/files/{$fid}/upload/address", $token, $req);
        $address->assertOk()->assertJsonPath('data.method', 'PUT');
        $putUrl = $address->json('data.url');
        $sendBack = $address->json('data.send_back_params');
        $this->assertArrayHasKey('upload_id', $sendBack);

        // WPS 集群把字节 PUT 到直链（无鉴权头）
        $put = $this->call('PUT', substr($putUrl, strlen('http://wo.test/wps')), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $v2);
        $put->assertOk()->assertJsonPath('sha1', sha1($v2));
        // 同一个槽不能推两次
        $this->call('PUT', substr($putUrl, strlen('http://wo.test/wps')), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $v2)->assertStatus(409);

        $complete = $this->wps('POST', "/v3/3rd/files/{$fid}/upload/complete", $token, [
            'request' => $req,
            'response' => ['status_code' => 200, 'headers' => [], 'body' => base64_encode('{"ok":true}')],
            'send_back_params' => $sendBack,
        ]);
        $complete->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.id', $fid)->assertJsonPath('data.version', 2)->assertJsonPath('data.size', strlen($v2))->assertJsonPath('data.modifier_id', '42');

        Storage::disk('local')->assertExists("weboffice/7/{$fid}/v2.docx");
        Storage::disk('local')->assertExists("weboffice/7/{$fid}/v1.docx");
        $this->assertSame(2, WebOfficeFile::query()->where('file_id', $fid)->value('version'));

        // 历史版本：倒序；某版本的下载直链拉到的是旧字节
        $versions = $this->wps('GET', "/v3/3rd/files/{$fid}/versions?offset=0&limit=10", $token);
        $versions->assertOk()->assertJsonPath('data.0.version', 2)->assertJsonPath('data.1.version', 1);
        $this->wps('GET', "/v3/3rd/files/{$fid}/versions/1", $token)->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.size', strlen(self::DOCX));
        $old = $this->wps('GET', "/v3/3rd/files/{$fid}/versions/1/download", $token)->json('data.url');
        $this->assertSame(self::DOCX, $this->get(substr($old, strlen('http://wo.test/wps')))->getFile()->getContent());

        // 校验和不一致 → complete 失败，不产生版本
        $bad = ['name' => '周报.docx', 'size' => 3, 'digest' => ['sha1' => sha1('zzz')], 'is_manual' => false];
        $addr2 = $this->wps('POST', "/v3/3rd/files/{$fid}/upload/address", $token, $bad)->json('data');
        $this->call('PUT', substr($addr2['url'], strlen('http://wo.test/wps')), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], 'not-zzz')->assertOk();
        $this->wps('POST', "/v3/3rd/files/{$fid}/upload/complete", $token, ['request' => $bad, 'response' => ['status_code' => 200], 'send_back_params' => $addr2['send_back_params']])
            ->assertStatus(400)->assertJsonPath('code', 40002);
        $this->assertSame(2, WebOfficeFile::query()->where('file_id', $fid)->value('version'));

        // 业务侧看得到两个版本，能下某个版本
        $show = $this->getJson("/api/v1/weboffice/documents/{$fid}", $this->gateway());
        $show->assertOk()->assertJsonPath('data.version', 2)->assertJsonCount(2, 'data.versions');
        $this->get("/api/v1/weboffice/documents/{$fid}/download?v=1", $this->gateway())->assertOk();
    }

    public function test_single_phase_upload_and_rename(): void
    {
        $doc = $this->register();
        $fid = $doc['file_id'];
        $token = $doc['token']['token'];
        $v2 = 'PK-v2';

        $signer = new WpsSignature(config('weboffice.app_id'), config('weboffice.app_secret'));
        // multipart：Body 的 md5 我们算不出来和 WPS 一样的边界串，这里按文档只要求签名能过 —— 用「空 Body 走 URI」的分支模拟（WPS 实际会算 multipart 原文）
        $path = "/v3/3rd/files/{$fid}/upload";
        $date = gmdate('D, d M Y H:i:s').' GMT';
        $md5 = md5($path);
        config(['weboffice.signature_enabled' => false]);
        $res = $this->call('POST', $path, ['name' => '周报-改.docx', 'size' => strlen($v2), 'sha1' => sha1($v2), 'is_manual' => 'true'], [],
            ['file' => UploadedFile::fake()->createWithContent('周报.docx', $v2)],
            $this->transformHeadersToServerVars(['X-WebOffice-Token' => $token, 'Date' => $date, 'Content-Md5' => $md5, 'Authorization' => $signer->sign($md5, '', $date)]));
        $res->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.name', '周报-改.docx');

        $this->wps('PUT', "/v3/3rd/files/{$fid}/name", $token, ['name' => '总结'])->assertOk()->assertJsonPath('data.name', '总结.docx');
    }

    /** 页脚锁：登记时 lock_footer=1，编辑器保存回来的文件页脚被改了也会换回登记那版的页脚；业务重新登记（源变了）则新页脚成为新的锁 */
    public function test_locked_footer_is_restored_on_every_editor_save(): void
    {
        $source = DocxFooterGuardTest::sourceDocx();
        $post = fn (string $bytes, string $rev) => $this->call('POST', '/api/v1/weboffice/documents', ['key' => 'ai-report:5', 'source_rev' => $rev, 'lock_footer' => '1'], [],
            ['file' => UploadedFile::fake()->createWithContent('报告.docx', $bytes)], $this->transformHeadersToServerVars($this->gateway()));
        $res = $post($source, 'fp-1');
        $this->assertSame(201, $res->status(), $res->getContent());
        $doc = $res->json('data');
        $this->assertTrue($doc['lock_footer']);
        $fid = $doc['file_id'];
        $token = $doc['token']['token'];

        // 编辑器保存：第 1 节页脚被改成 HACKED、换了图、还多了一节
        $saved = DocxFooterGuardTest::savedDocx();
        config(['weboffice.signature_enabled' => false]);
        $save = fn (string $bytes) => $this->call('POST', "/v3/3rd/files/{$fid}/upload", ['name' => '报告.docx', 'size' => strlen($bytes), 'sha1' => sha1($bytes), 'is_manual' => 'true'], [],
            ['file' => UploadedFile::fake()->createWithContent('报告.docx', $bytes)], $this->transformHeadersToServerVars(['X-WebOffice-Token' => $token]));
        // 回给 WPS 的是版本 2（它按这个号缓存自己存的那份）；库里最新是 3（同内容），下次 WPS 看文件信息发现 3≠2 就会重新下载带页脚的
        $save($saved)->assertOk()->assertJsonPath('data.version', 2);
        $this->get("/api/v1/weboffice/documents/{$fid}", $this->gateway())->assertOk()->assertJsonPath('data.version', 3);
        $this->wps('GET', "/v3/3rd/files/{$fid}", $token)->assertOk()->assertJsonPath('data.version', 3);

        foreach ([2, 3] as $v) {
            $vz = DocxFooterGuardTest::unzip((string) file_get_contents($this->get("/api/v1/weboffice/documents/{$fid}/download?v={$v}", $this->gateway())->assertOk()->getFile()->getPathname()));
            $all = implode('', $vz);
            $this->assertStringContainsString('BODY-TEXT-EDITED', $vz['word/document.xml'], "v{$v} 正文改动保留");
            $this->assertStringContainsString('LOCK-A', $all, "v{$v} 锁定的页脚回来了");
            $this->assertStringContainsString("\x89PNG-LOCK-A", $all, "v{$v} 二维码图片回来了");
            $this->assertStringNotContainsString('HACKED', $all, "v{$v} 被改的页脚没了");
            $this->assertSame(3, substr_count($vz['word/document.xml'], '<w:footerReference'));
        }

        // 页脚没动的保存（比如直接存回我们恢复过的那份）：正常 +1，不多记版本
        $clean = (string) file_get_contents($this->get("/api/v1/weboffice/documents/{$fid}/download?v=3", $this->gateway())->getFile()->getPathname());
        $save($clean)->assertOk()->assertJsonPath('data.version', 4);
        $this->get("/api/v1/weboffice/documents/{$fid}", $this->gateway())->assertJsonPath('data.version', 4);

        // 源文件没变 → 复用，不加版本；源文件变了（新页脚 LOCK-C）→ 版本 5 成为新的锁，之后保存按 LOCK-C 套
        $this->assertSame(4, $post($source, 'fp-1')->json('data.version'));
        $source2 = DocxFooterGuardTest::zip(array_replace(DocxFooterGuardTest::unzip($source), ['word/footer1.xml' => str_replace('LOCK-A', 'LOCK-C', DocxFooterGuardTest::unzip($source)['word/footer1.xml'])]));
        $this->assertSame(5, $post($source2, 'fp-2')->json('data.version'));
        $save($saved)->assertOk()->assertJsonPath('data.version', 6);
        $this->get("/api/v1/weboffice/documents/{$fid}", $this->gateway())->assertJsonPath('data.version', 7);
        $v6 = implode('', DocxFooterGuardTest::unzip((string) file_get_contents($this->get("/api/v1/weboffice/documents/{$fid}/download?v=6", $this->gateway())->getFile()->getPathname())));
        $this->assertStringContainsString('>LOCK-C<', $v6);
        $this->assertStringNotContainsString('>LOCK-A<', $v6);
        $this->assertStringNotContainsString('HACKED', $v6);

        // 没开锁的文档：保存件原样落版本
        $plain = $this->register('普通.docx');
        config(['weboffice.signature_enabled' => false]);
        $this->call('POST', "/v3/3rd/files/{$plain['file_id']}/upload", ['name' => '普通.docx', 'size' => strlen($saved), 'sha1' => sha1($saved), 'is_manual' => 'true'], [],
            ['file' => UploadedFile::fake()->createWithContent('普通.docx', $saved)], $this->transformHeadersToServerVars(['X-WebOffice-Token' => $plain['token']['token']]))->assertOk();
        $this->assertStringContainsString('HACKED', (string) file_get_contents($this->get("/api/v1/weboffice/documents/{$plain['file_id']}/download?v=2", $this->gateway())->getFile()->getPathname()));
    }

    /** 线上 WPS 请求的是 http://host:5174/wps/v3/3rd/files/x，md5 按带 /wps 前缀的 URI 算；反代去掉前缀后我们也要能对上 */
    public function test_signature_accepts_uri_with_public_base_prefix(): void
    {
        $doc = $this->register();
        $fid = $doc['file_id'];
        $token = $doc['token']['token'];
        $signer = new WpsSignature(config('weboffice.app_id'), config('weboffice.app_secret'));
        $date = gmdate('D, d M Y H:i:s').' GMT';

        $md5 = md5("/wps/v3/3rd/files/{$fid}");
        $headers = ['Date' => $date, 'Content-Md5' => $md5, 'Authorization' => $signer->sign($md5, '', $date), 'X-App-Id' => config('weboffice.app_id'), 'X-WebOffice-Token' => $token];
        $this->get("/v3/3rd/files/{$fid}", $headers)->assertOk()->assertJsonPath('data.id', $fid);

        // 反代头给的前缀也认（public_base 是别的路径时靠它）
        $md5b = md5("/office-cb/v3/3rd/files/{$fid}");
        $headersB = ['Date' => $date, 'Content-Md5' => $md5b, 'Authorization' => $signer->sign($md5b, '', $date), 'X-App-Id' => config('weboffice.app_id'), 'X-WebOffice-Token' => $token, 'X-Forwarded-Prefix' => '/office-cb'];
        $this->get("/v3/3rd/files/{$fid}", $headersB)->assertOk();
        // 没有这个头就对不上
        unset($headersB['X-Forwarded-Prefix']);
        $this->get("/v3/3rd/files/{$fid}", $headersB)->assertStatus(401);
    }

    public function test_signature_and_token_rejections(): void
    {
        $doc = $this->register();
        $fid = $doc['file_id'];
        $token = $doc['token']['token'];

        // 没签名
        $this->get("/v3/3rd/files/{$fid}", ['X-WebOffice-Token' => $token])->assertStatus(401)->assertJsonPath('code', 40100);
        // 签名对但 token 错
        $this->wps('GET', "/v3/3rd/files/{$fid}", 'nope')->assertStatus(401)->assertJsonPath('code', 40102);
        // token 过期
        WebOfficeToken::query()->where('token', $token)->update(['expires_at' => now()->subMinute()]);
        $this->wps('GET', "/v3/3rd/files/{$fid}", $token)->assertStatus(401);
        // 拿 A 的 token 读 B
        $other = $this->register('b.docx');
        $this->wps('GET', "/v3/3rd/files/{$fid}", $other['token']['token'])->assertStatus(403)->assertJsonPath('code', 40300);
        // 重新签 token 后又能读
        $fresh = $this->postJson("/api/v1/weboffice/documents/{$fid}/token", [], $this->gateway())->assertOk()->json('data.token.token');
        $this->wps('GET', "/v3/3rd/files/{$fid}", $fresh)->assertOk();
    }

    public function test_dedupe_key_reuses_document_and_url_source_with_allowlist(): void
    {
        $a = $this->register('r.docx', true, 'ai-report:3');
        $b = $this->register('r.docx', true, 'ai-report:3');
        $this->assertSame($a['file_id'], $b['file_id']);
        $this->assertSame(1, $b['version'], '源文件没变：原样复用');
        $this->assertSame(1, WebOfficeFile::query()->count());

        // 源文件变了（例如报告版式更新）：同一个 key 叠一个新版本，而不是另建文档
        $changed = UploadedFile::fake()->createWithContent('r.docx', self::DOCX.'-layout-v2');
        $c = $this->call('POST', '/api/v1/weboffice/documents', ['key' => 'ai-report:3'], [], ['file' => $changed], $this->transformHeadersToServerVars($this->gateway()))->json('data');
        $this->assertSame($a['file_id'], $c['file_id']);
        $this->assertSame(2, $c['version']);
        $this->assertSame(1, WebOfficeFile::query()->count());
        // 再用同样的新源文件登记：不再加版本
        $d = $this->call('POST', '/api/v1/weboffice/documents', ['key' => 'ai-report:3'], [], ['file' => UploadedFile::fake()->createWithContent('r.docx', self::DOCX.'-layout-v2')], $this->transformHeadersToServerVars($this->gateway()))->json('data');
        $this->assertSame(2, $d['version']);

        // 带 source_rev：字节每次都不同（docx 时间戳）也按 rev 判断；rev 没变不加版本，rev 变了才加
        $post = fn (string $bytes, string $rev) => $this->call('POST', '/api/v1/weboffice/documents', ['key' => 'ai-report:9', 'source_rev' => $rev], [], ['file' => UploadedFile::fake()->createWithContent('r.docx', $bytes)], $this->transformHeadersToServerVars($this->gateway()))->json('data');
        $r1 = $post('PK-render-1', 'fp-A');
        $r2 = $post('PK-render-2', 'fp-A');
        $r3 = $post('PK-render-3', 'fp-B');
        $this->assertSame($r1['file_id'], $r3['file_id']);
        $this->assertSame([1, 1, 2], [$r1['version'], $r2['version'], $r3['version']]);

        Http::fake([
            'gateway.test/storage/x/plan.xlsx' => Http::response("PK\x03\x04xlsx", 200, ['Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode('计划.xlsx')]),
            'files.test/*' => Http::response('%PDF-1.4 fake', 200),
            'evil.test/*' => Http::response('x', 200),
        ]);
        $rel = $this->postJson('/api/v1/weboffice/documents', ['url' => '/storage/x/plan.xlsx'], $this->gateway());
        $rel->assertCreated()->assertJsonPath('data.name', '计划.xlsx')->assertJsonPath('data.office_type', 's')->assertJsonPath('data.source_type', 'url');
        $this->postJson('/api/v1/weboffice/documents', ['url' => 'http://files.test/a/b.pdf'], $this->gateway())->assertCreated()->assertJsonPath('data.office_type', 'f')->assertJsonPath('data.name', 'b.pdf');
        $this->postJson('/api/v1/weboffice/documents', ['url' => 'http://evil.test/a.docx'], $this->gateway())->assertStatus(422);
        $this->postJson('/api/v1/weboffice/documents', ['url' => 'http://files.test/a.exe'], $this->gateway())->assertStatus(422);

        // 跨公司看不到
        $this->getJson('/api/v1/weboffice/documents/'.$a['file_id'], ['X-Company-Id' => '8', 'X-User-Id' => '1'])->assertStatus(404);
        // 没有网关上下文 → 401
        $this->getJson('/api/v1/weboffice/documents')->assertStatus(401);
        // config
        $this->getJson('/api/v1/weboffice/config', $this->gateway())->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.app_id', 'TESTAPPID001');

        // 删除清掉文件与 token
        $this->deleteJson('/api/v1/weboffice/documents/'.$a['file_id'], [], $this->gateway())->assertOk();
        Storage::disk('local')->assertMissing('weboffice/7/'.$a['file_id'].'/v1.docx');
        $this->assertSame(0, WebOfficeToken::query()->where('file_id', $a['file_id'])->count());
    }
}
