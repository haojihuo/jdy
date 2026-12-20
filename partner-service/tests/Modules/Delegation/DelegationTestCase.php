<?php

namespace Tests\Modules\Delegation;

use App\Modules\Delegation\Services\DelegationService;
use Database\Seeders\DelegationSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Core\CoreTestCase;
use Tests\Modules\Delegation\Fakes\FakeSandboxGateway;

/**
 * 委托测试基类：
 *  - 客户企业 500（超管 50、普通成员 51、审核人 52），伙伴企业 600（SW_SP·SW_STD，超管 60，团队里登记了 DELEGATE_STAFF 61、62），
 *    另一个伙伴企业 700（SW_SP，超管 70，与 500 无合作），另一个客户企业 800（超管 80）；
 *  - users / company / forms 三个下游全部 Http::fake，按顺序记在 $this->up 里；
 *  - 沙箱用 FakeSandboxGateway。
 */
abstract class DelegationTestCase extends CoreTestCase
{
    /** @var list<array{service:string, method:string, path:string, body:array}> */
    protected array $up = [];

    /** forms 回滚接口返回的单条结果 */
    protected string $formsResult = 'ok';

    protected FakeSandboxGateway $sandbox;

    protected int $partnerMid;

    protected int $partnerSid;

    protected int $otherMid;

    protected function setUp(): void
    {
        parent::setUp();
        config(['partner.delegation_enabled' => true, 'partner.sandbox_enabled' => true,
            'delegation.users_url' => 'http://users.test', 'delegation.company_url' => 'http://company.test', 'delegation.forms_url' => 'http://forms.test',
            // W4：网关推送（W2 的 GatewayNotifier）在单测里关掉，不去连本机 8081；需要断言的测试换成记录型假实现
            'delegation.gateway_url' => '']);
        $this->seed(DelegationSeeder::class);
        $this->sandbox = new FakeSandboxGateway();
        $this->app->instance('App\\Modules\\Sandbox\\Contracts\\SandboxGateway', $this->sandbox);

        $this->partnerMid = $this->activeMembership(600, 'SW_SP', 'SW_STD');
        $this->partnerSid = $this->subjectId($this->partnerMid);
        $this->otherMid = $this->activeMembership(700, 'SW_SP', 'SW_STD');
        foreach ([[600, 61, '员工甲'], [600, 62, '员工乙']] as [$c, $u, $n]) {
            DB::table('pt_company_staff')->insert(['company_id' => $c, 'user_id' => $u, 'role' => 'DELEGATE_STAFF', 'display_name' => $n, 'created_at' => now(), 'updated_at' => now()]);
        }
        // 企业 500 与伙伴 600 有生效中的合作
        DB::table('pd_cooperations')->insert(['company_id' => 500, 'subject_id' => $this->partnerSid, 'membership_id' => $this->partnerMid, 'role_code' => 'SW_SP',
            'origin' => 'company', 'initiator_side' => 'company', 'status' => 'accepted', 'active_key' => '500:'.$this->partnerSid, 'accepted_at' => now(),
            'created_at' => now(), 'updated_at' => now()]);
    }

    protected function fakeBilling(): void
    {
        // 先登记下游假应答（Http::fake 按登记顺序匹配），再走 Core 的 billing 假应答
        Http::fake([
            'users.test/*' => fn (HttpRequest $r) => $this->record('users', $r),
            'company.test/*' => fn (HttpRequest $r) => $this->record('company', $r),
            'forms.test/*' => function (HttpRequest $r) {
                $this->record('forms', $r);
                $ids = (array) ($r->data()['instance_ids'] ?? [$r->data()['instance_id'] ?? 'x']);

                return Http::response(['code' => 'OK', 'data' => ['items' => array_map(fn ($id) => ['instance_id' => $id, 'result' => $this->formsResult, 'reason' => $this->formsResult === 'ok' ? '' : 'CONFLICT'], $ids)]]);
            },
        ]);
        parent::fakeBilling();
    }

    private function record(string $service, HttpRequest $r)
    {
        $this->up[] = ['service' => $service, 'method' => $r->method(), 'path' => (string) parse_url($r->url(), PHP_URL_PATH).((string) parse_url($r->url(), PHP_URL_QUERY) !== '' ? '?'.parse_url($r->url(), PHP_URL_QUERY) : ''), 'body' => $r->data(),
            'headers' => ['svc' => $r->header('X-Internal-Service-Token')[0] ?? null, 'partner' => $r->header('X-Partner-Internal-Token')[0] ?? null]];

        return Http::response(['code' => 'OK', 'data' => ['ok' => true]]);
    }

    /** @return list<array> 某个下游接口的调用 */
    protected function calls(string $service, string $method, string $pathPrefix): array
    {
        return array_values(array_filter($this->up, fn ($c) => $c['service'] === $service && $c['method'] === $method && str_starts_with($c['path'], $pathPrefix)));
    }

    protected function lastGrants(string $kind): ?array
    {
        $list = array_values(array_filter($this->calls('users', 'PUT', '/api/v1/internal/jdy2/delegate/grants'), fn ($c) => ($c['body']['target_kind'] ?? '') === $kind));

        return $list === [] ? null : $list[count($list) - 1]['body'];
    }

    protected function dataScope(): array
    {
        return ['systems' => [['system_id' => 11, 'system_name' => '客户台账', 'mode' => 'data', 'columns' => [
            ['column_id' => 101, 'ops' => ['create', 'update', 'export']], ['column_id' => 102, 'ops' => ['view']],
        ]]], 'sensitive_fields' => [['system_id' => 11, 'column_id' => 101, 'field_code' => 'phone', 'mask_rule' => 'phone']], 'bulk_delete_confirm' => 20];
    }

    /** 企业 500 建一张数据维护草稿 */
    protected function draft(array $over = []): array
    {
        $res = $this->postJson('/api/v1/partner/delegations/customer', $over + [
            'types' => ['data'], 'partner_subject_id' => $this->partnerSid, 'scope' => $this->dataScope(),
            'deliver_by' => now()->addDays(10)->format('Y-m-d H:i:s'), 'reviewer_user_ids' => [52], 'requirement_md' => '整理客户台账',
        ], $this->gw(500, 50));
        $res->assertStatus(201);

        return $res->json('data');
    }

    protected function sent(array $over = []): int
    {
        $id = (int) $this->draft($over)['id'];
        $this->postJson("/api/v1/partner/delegations/customer/$id/send", [], $this->gw(500, 50))->assertOk();

        return $id;
    }

    /** 发出 + 伙伴接受（61 = lead 能进生产，62 = data_operator） */
    protected function accepted(array $over = [], array $staff = [['user_id' => 61, 'role' => 'lead'], ['user_id' => 62, 'role' => 'data_operator']]): int
    {
        $id = $this->sent($over);
        $this->postJson("/api/v1/partner/delegations/workbench/$id/accept", ['staff' => $staff, 'ai_payer_confirmed' => true], $this->gw(600, 60))->assertOk();

        return $id;
    }

    protected function st(int $id): string
    {
        return (string) DB::table('dlg_delegations')->where('id', $id)->value('status');
    }

    protected function ctx(int $id, int $userId, int $companyId): array
    {
        return $this->getJson("/api/v1/internal/partner/delegate-context?delegation_id=$id&user_id=$userId&company_id=$companyId", $this->internal())->assertOk()->json('data');
    }

    protected function svc(): DelegationService
    {
        return app(DelegationService::class);
    }
}
