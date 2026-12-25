<?php

namespace Tests\Feature;

use App\Domain\Menus\MenuAssemblyService;
use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 附件权限（S06-1 / S06-4 / S06-10 / S06-13，overlay 新增文件）。12 号企业：5 = 员工甲（上传人）、6 = 员工乙、9 = 企业超管；8 在 13 号企业。
 * 跑法（网关目录下）：php vendor/bin/phpunit tests/Feature/Jdy2FileAccessGatewayTest.php
 */
class Jdy2FileAccessGatewayTest extends TestCase
{
    private const FORM_KEY = '12/cube-form/1-2-a/2026/12/16/11111111-1111-4111-8111-111111111111.png';

    private const HIDDEN_KEY = '12/cube-form/1-2-a/2026/12/16/22222222-2222-4222-8222-222222222222.pdf';

    private const ICON_KEY = '12/system-app/icon/2026/12/16/33333333-3333-4333-8333-333333333333.png';

    /** @var array<int, array<string, mixed>> */
    private array $files = [];

    /** @var list<ClientRequest> */
    private array $calls = [];

    /** @var array<string, mixed> 审批详情的应答 */
    private array $approval = [];

    private bool $ossDown = false;

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.billing_enforce' => false, 'oss.raw_token' => 'raw-secret-for-test',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub', 'atomic.oss_url' => 'http://oss.stub',
            'atomic.workflow_url' => 'http://workflow.stub', 'atomic.partner_url' => 'http://partner.stub', 'atomic.partner_gateway_token' => 'pgw-token', 'atomic.billing_url' => 'http://billing.stub',
            'atomic.print_url' => 'http://print.stub', 'atomic.forms_url' => 'http://forms.stub',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_files.access' => 'enforce', 'jdy2_files.refs' => 'log', 'jdy2_files.sign' => true,
        ]);
        $this->files = [
            100 => $this->row('cube-form', 5, self::FORM_KEY),
            101 => $this->row('cube-form', 5, self::HIDDEN_KEY),
            102 => $this->row('system-app', 5, self::ICON_KEY),
            103 => $this->row('cube-form', null, '12/cube-form/x/2025/01/01/44444444-4444-4444-8444-444444444444.png'),
            110 => $this->row('approval-signature', 5),
            111 => $this->row('approval-signature', 6),
            112 => $this->row('approval-signature', 6, null, ['trashed' => true]),
            113 => $this->row('approval-signature', 6, null, ['mime_type' => 'text/plain']),
            120 => $this->row('company-contract', 5),
            130 => $this->row('partner-contract', 5),
            140 => $this->row('cube-form', 5, null, ['used' => false]),
            150 => $this->row('billing-receipt', null),
            200 => $this->row('cube-form', 8, null, ['enterprise_id' => 13]),
        ];
        $mock = $this->partialMock(MenuAssemblyService::class);
        $mock->shouldReceive('isCurrentCompanySuperAdmin')->andReturnUsing(static fn (int $c, int $u): bool => $u === 9);
        Http::fake(fn (ClientRequest $r) => $this->answer($r));
    }

    /** @param array<string, mixed> $extra */
    private function row(string $domain, ?int $by, ?string $key = null, array $extra = []): array
    {
        $uuid = sprintf('%08d-0000-4000-8000-%012d', random_int(1, 99999999), random_int(1, 99999999));

        return $extra + ['found' => true, 'enterprise_id' => 12, 'biz_domain' => $domain, 'created_by' => $by, 'mime_type' => 'image/png', 'trashed' => false,
            'used' => true, 'object_key' => $key ?? "12/$domain/b/2026/12/16/$uuid.png", 'public_base' => 'https://pub.test/storage'];
    }

    private function answer(ClientRequest $r): mixed
    {
        $this->calls[] = $r;
        $url = $r->url();
        if (str_contains($url, 'users.stub')) {
            $u = (int) substr((string) ($r->header('Authorization')[0] ?? ''), -1);

            return Http::response(['user_id' => $u, 'company_id' => $u === 8 ? 13 : 12, 'username' => 'u'.$u]);
        }
        if (str_contains($url, 'oss.stub')) {
            if ($this->ossDown) {
                return Http::response('', 500);
            }
            if (str_contains($url, 'mark-used')) {
                return Http::response(['marked' => 1]);
            }
            if (str_contains($url, 'internal/jdy2/oss/recycle-bin')) {
                return Http::response([['id' => 1, 'created_by' => (int) $r->data()['created_by']]]);
            }
            if (preg_match('#/files/(\d+)(/\w[\w-]*)?$#', $url, $m) === 1) {
                $f = $this->files[(int) $m[1]] ?? ['found' => false];
                if (($m[2] ?? '') === '/owner') {
                    return Http::response($f);
                }

                return Http::response(['id' => (int) $m[1], 'biz_domain' => $f['biz_domain'] ?? null, 'enterprise_id' => 12,
                    'access_url' => str_starts_with((string) ($f['biz_domain'] ?? ''), 'approval') ? null : 'https://pub.test/storage/'.($f['object_key'] ?? '')]);
            }

            return Http::response([['id' => 1], ['id' => 2]]);
        }
        if (str_contains($url, 'workflow.stub')) {
            return Http::response($this->approval);
        }
        if (str_contains($url, 'print.stub')) {
            return Http::response('<img src="https://pub.test/storage/'.self::FORM_KEY.'">', 200, ['Content-Type' => 'text/html']);
        }
        if (str_contains($url, 'partner.stub')) {
            return Http::response(['data' => ['contracts' => [['id' => 7, 'files' => [['file_id' => 130, 'name' => 'a.png'], ['file_id' => 120]]]], 'note' => '/api/v1/partner/files/131 见附件']]);
        }

        return Http::response(['data' => []]);
    }

    private function as(int $user, string $method, string $uri, array $body = []): TestResponse
    {
        GatewayIdentity::flushMemo();

        return $this->json($method, '/api/v1/'.$uri, $body, ['Authorization' => 'Bearer tk-'.$user]);
    }

    public function test_colleague_cannot_open_a_file_by_number(): void
    {
        $this->as(6, 'GET', 'oss/files/100')->assertStatus(404);
        $this->as(6, 'GET', 'oss/files/120/raw')->assertStatus(404);
        $this->as(6, 'GET', 'oss/files/110/raw')->assertStatus(404);
        $this->as(6, 'POST', 'oss/files/101/temporary-url')->assertStatus(404);
        $this->as(6, 'GET', 'oss/files/150/raw')->assertStatus(404);
        $this->as(8, 'GET', 'oss/files/100')->assertStatus(404);
        $this->as(5, 'GET', 'oss/files/200')->assertStatus(404);
    }

    public function test_uploader_super_admin_public_and_unknown_legacy_still_open(): void
    {
        $this->as(5, 'GET', 'oss/files/100')->assertOk();
        $this->as(9, 'GET', 'oss/files/100')->assertOk();
        $this->as(9, 'GET', 'oss/files/120/raw')->assertOk();
        $this->as(6, 'GET', 'oss/files/102')->assertOk()->assertJsonPath('access_url', 'https://pub.test/storage/'.self::ICON_KEY);
        $this->as(6, 'GET', 'oss/files/103')->assertOk();
    }

    public function test_log_mode_lets_everything_through_and_off_skips(): void
    {
        config(['jdy2_files.access' => 'log']);
        $this->as(6, 'GET', 'oss/files/100')->assertOk();
        config(['jdy2_files.access' => 'off']);
        $this->as(6, 'GET', 'oss/files/100')->assertOk();
        $this->as(6, 'DELETE', 'oss/files/100')->assertStatus(403);
    }

    public function test_seeing_the_record_opens_its_files_but_not_the_hidden_ones(): void
    {
        $this->approval = ['id' => 1, 'root_values' => ['att' => [['id' => 100, 'url' => 'https://pub.test/storage/'.self::FORM_KEY]]], 'logs' => [['signature_file_id' => 110]]];
        $res = $this->as(6, 'GET', 'approval-runtime/instances/1?system_id=1')->assertOk();
        $this->assertMatchesRegularExpression('#^https://pub\.test/storage/'.preg_quote(self::FORM_KEY, '#').'\?jt=[a-z0-9]+-[\w-]{24}$#', $res->json('root_values.att.0.url'));
        $this->as(6, 'GET', 'oss/files/100')->assertOk();
        $this->as(6, 'GET', 'oss/files/101')->assertStatus(404);
        $sig = $this->as(6, 'GET', 'oss/files/110')->assertOk();
        $this->assertStringContainsString('?jt=', (string) $sig->json('access_url'));
        // 记的是人：别的同事没看过这张单，还是打不开
        $this->as(7, 'GET', 'oss/files/100')->assertStatus(404);
    }

    public function test_business_numbers_only_open_their_own_kind(): void
    {
        $this->as(6, 'GET', 'partner/files/130')->assertStatus(404);
        $this->as(6, 'GET', 'partner/cooperations/7')->assertOk();
        $this->as(6, 'GET', 'partner/files/130')->assertOk();
        $this->as(6, 'GET', 'oss/files/120/raw')->assertStatus(404); // 合作伙伴的数据里写了合同编号，也换不到合同
    }

    public function test_cannot_reference_a_file_you_cannot_see(): void
    {
        $this->as(6, 'POST', 'partner/complaints', ['evidence' => [['file_id' => 130]]])->assertStatus(422)->assertJsonPath('code', 'FILE_NOT_VISIBLE');
        $this->as(6, 'POST', 'partner/complaints', ['evidence' => ['/api/v1/partner/files/130']])->assertStatus(422);
        $this->as(5, 'POST', 'partner/complaints', ['evidence' => [['file_id' => 130]]])->assertOk();
        $this->assertNotNull(collect($this->calls)->first(fn (ClientRequest $r) => str_contains($r->url(), 'mark-used') && $r->data()['ids'] === [130]));
    }

    public function test_signature_is_stripped_before_saving_and_files_are_marked_used(): void
    {
        $this->approval = ['url' => '/storage/'.self::FORM_KEY];
        $url = $this->as(5, 'GET', 'approval-runtime/instances/1?system_id=1')->json('url');
        $this->calls = [];
        $this->as(5, 'POST', 'partner/complaints', ['content' => '<p><img src="'.$url.'"></p>', 'title' => 'x'])->assertOk();
        $sent = collect($this->calls)->first(fn (ClientRequest $r) => str_contains($r->url(), 'partner.stub'));
        $this->assertStringNotContainsString('jt=', $sent->body());
        $mark = collect($this->calls)->first(fn (ClientRequest $r) => str_contains($r->url(), 'mark-used'));
        $this->assertSame([self::FORM_KEY], $mark->data()['keys']);
    }

    public function test_unseen_path_is_logged_then_refused(): void
    {
        $body = ['content' => '/storage/'.self::HIDDEN_KEY];
        $this->as(6, 'POST', 'partner/complaints', $body)->assertOk();
        Cache::flush();
        config(['jdy2_files.refs' => 'enforce']);
        $this->as(6, 'POST', 'partner/complaints', $body)->assertStatus(422)->assertJsonPath('code', 'FILE_REF_EXPIRED');
    }

    public function test_delete_restore_and_recycle_bin(): void
    {
        $this->as(6, 'DELETE', 'oss/files/140')->assertStatus(403);
        $this->as(6, 'POST', 'oss/files/140/restore')->assertStatus(403);
        $this->as(5, 'DELETE', 'oss/files/140')->assertOk();
        $this->as(9, 'DELETE', 'oss/files/140')->assertOk();
        $this->as(5, 'DELETE', 'oss/files/100')->assertStatus(409)->assertJsonPath('code', 'FILE_IN_USE');
        $this->as(9, 'DELETE', 'oss/files/120')->assertStatus(409);
        $this->assertSame([['id' => 1, 'created_by' => 6]], $this->as(6, 'GET', 'oss/recycle-bin')->assertOk()->json());
        $this->as(9, 'GET', 'oss/recycle-bin')->assertOk()->assertJsonCount(2);
    }

    public function test_approval_signature_must_be_your_own(): void
    {
        $this->approval = ['ok' => true];
        foreach ([110 => '别人的', 99999999 => '不存在', 100 => '不是签名', 112 => '已删除', 113 => '不是图片', 200 => '别家企业'] as $id => $why) {
            $this->as(6, 'POST', 'approval-runtime/tasks/1/actions?system_id=1', ['system_id' => 1, 'action' => 'approve', 'signature_file_id' => $id])->assertStatus(422);
        }
        $this->as(6, 'POST', 'approval-runtime/tasks/1/actions?system_id=1', ['system_id' => 1, 'action' => 'approve', 'signature_file_id' => '110abc'])->assertStatus(422);
        $this->as(6, 'POST', 'approval-runtime/tasks/1/actions?system_id=1', ['system_id' => 1, 'action' => 'approve', 'signature_file_id' => 111])->assertOk();
        $this->as(6, 'POST', 'approval-runtime/tasks/1/actions?system_id=1', ['system_id' => 1, 'action' => 'approve'])->assertOk();
        $this->ossDown = true;
        $this->as(6, 'POST', 'approval-runtime/tasks/1/actions?system_id=1', ['system_id' => 1, 'action' => 'approve', 'signature_file_id' => 111])->assertStatus(503);
    }

    public function test_print_export_never_signs_what_the_client_wrote(): void
    {
        config(['jdy2_dataplane.print_read_guard' => 'off']);
        $res = $this->call('POST', '/api/v1/print-templates/1/export', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer tk-6', 'CONTENT_TYPE' => 'application/json'], '{}');
        $this->assertStringNotContainsString('jt=', (string) $res->getContent());
    }

    public function test_temporary_url_is_short_and_bad_number_is_404(): void
    {
        $url = (string) $this->as(5, 'POST', 'oss/files/100/temporary-url', ['ttl_seconds' => 120])->assertOk()->json('temporary_url');
        $this->assertSame(1, preg_match('/\?jt=([0-9a-z]+)-/', $url, $m));
        $this->assertEqualsWithDelta(time() + 120, (int) base_convert($m[1], 36, 10), 5);
        $this->as(5, 'GET', 'oss/files/1abc')->assertStatus(404);
    }

    public function test_upload_asks_oss_for_json_errors(): void
    {
        $this->post('/api/v1/oss/files', ['biz_domain' => 'cube-form', 'file' => UploadedFile::fake()->create('a.pdf', 10)], ['Authorization' => 'Bearer tk-5', 'Accept' => 'application/json']);
        $sent = collect($this->calls)->first(fn (ClientRequest $r) => str_contains($r->url(), 'oss.stub') && $r->method() === 'POST');
        $this->assertSame(['application/json'], $sent->header('Accept'));
    }

    public function test_old_receipt_and_contract_addresses_are_never_signed(): void
    {
        config(['jdy2_files.link_key' => 'k']);
        foreach (['billing-receipt', 'company-contract', 'company-contract-voucher'] as $d) {
            $u = 'https://pub.test/storage/12/'.$d.'/RC1/2026/12/16/11111111-1111-4111-8111-111111111111.png';
            $seen = [];
            $this->assertSame($u, \App\Support\Jdy2\Jdy2FileLink::signText($u.'?jt=abc-'.str_repeat('x', 24), $seen));
            $this->assertSame([], $seen);
        }
    }

    /** 第一步（sign 关）：返回内容一个字不改，只认「看过」 */
    public function test_phase_one_changes_no_response_but_still_guards(): void
    {
        config(['jdy2_files.sign' => false]);
        $u = 'https://pub.test/storage/'.self::FORM_KEY;
        $this->approval = ['id' => 1, 'root_values' => ['att' => [['id' => 100, 'url' => $u]], 'html' => '<img src="'.$u.'">'], 'logs' => [['signature_file_id' => 110]]];
        $this->as(6, 'GET', 'oss/files/100')->assertStatus(404);
        $res = $this->as(6, 'GET', 'approval-runtime/instances/1?system_id=1')->assertOk();
        $this->assertSame(json_encode($this->approval), $res->getContent());
        $this->as(6, 'GET', 'oss/files/100')->assertOk()->assertJsonPath('access_url', $u);
        $this->assertSame('', (string) $this->as(6, 'GET', 'oss/files/110')->assertOk()->json('access_url'));
        $this->as(6, 'GET', 'oss/files/101')->assertStatus(404);
        $this->as(6, 'DELETE', 'oss/files/140')->assertStatus(403);
    }

    /** 看过的记录被清掉时，审批单里带着同事传的附件也要能提交；只拦能换到权限的 */
    public function test_reference_blocks_only_what_would_open_the_file(): void
    {
        $this->approval = ['ok' => true];
        $body = ['system_id' => 1, 'action' => 'approve', 'root_values' => ['att' => [['file_id' => 100]]]];
        $this->as(6, 'POST', 'approval-runtime/tasks/1/actions?system_id=1', $body)->assertOk();
        $this->as(6, 'GET', 'oss/files/100')->assertStatus(404);
        $this->as(6, 'POST', 'approval-runtime/tasks/1/actions?system_id=1', ['x' => ['signature_file_id' => 110]] + $body)->assertStatus(422);
        $this->as(6, 'POST', 'data-factory/file-import/jobs', ['oss_file_id' => 100])->assertStatus(422)->assertJsonPath('code', 'FILE_NOT_VISIBLE');
        $this->as(6, 'POST', 'company-cert/licenses/100/recognize')->assertStatus(422);
    }

    /** 看过之后页面开着几天再点，还能打开；过了一周要重新打开单据，重新打开就又能看 */
    public function test_seen_lasts_a_week_and_reopening_renews_it(): void
    {
        $this->approval = ['id' => 1, 'root_values' => ['att' => [['id' => 100, 'url' => 'https://pub.test/storage/'.self::FORM_KEY]]], 'logs' => [['signature_file_id' => 110]]];
        $open = fn () => $this->as(6, 'GET', 'approval-runtime/instances/1?system_id=1')->assertOk();
        $open();
        $this->travel(4)->days();
        $this->as(6, 'GET', 'oss/files/100')->assertOk();
        $this->as(6, 'GET', 'oss/files/110/raw')->assertOk();
        $this->travel(4)->days();
        $this->as(6, 'GET', 'oss/files/110/raw')->assertStatus(404);
        $open();
        $this->as(6, 'GET', 'oss/files/110/raw')->assertOk();
        $this->as(6, 'GET', 'oss/files/100')->assertOk();
    }

    public function test_file_lists_under_custom_field_names_are_recognised(): void
    {
        $f = \App\Support\Jdy2\Jdy2FileAccess::class;
        $this->assertSame([31, 32], $f::ids(['data' => ['营业执照' => [['id' => 31, 'name' => 'a.png', 'size' => 10, 'type' => 'image/png'], ['id' => 32, 'name' => 'b', 'size' => '9']], 'item' => ['id' => 5, 'name' => '不是文件']]]));
        $this->assertTrue($f::inFamily('company-cert', $f::family('platform/customers/24/info')));
        $this->assertTrue($f::inFamily('company-contract', $f::family('platform/customers/24/contracts')));
        $this->assertSame([], $f::family('forms/instances'));
    }
}
