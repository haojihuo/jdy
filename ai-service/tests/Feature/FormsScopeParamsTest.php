<?php

namespace Tests\Feature;

use App\Insight\Access\FormAccess;
use App\Insight\Tools\FormsQueryClient;
use App\Models\AiFormSemantic;
use App\Publish\TenantWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 复核 R3-01：带权限头（X-Form-Access-Enforce）直连 forms-service 的请求，必须把 definition 真正所属的
 * 应用和栏目带上，否则被它的栏目核对（Jdy2FormAccessColumnGuard）一律 403。
 * 这里的假 forms-service 照那个守卫的规则判：定义 502 属于应用 18 / 栏目 102。
 */
class FormsScopeParamsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{method: string, path: string, data: array<string, mixed>}> */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['atomic.forms_url' => 'http://forms.stub', 'atomic.internal_service_token' => 'svc-test-token']);

        Http::fake(function (ClientRequest $request) {
            $data = $request->data();
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $data += $query;
            $this->seen[] = ['method' => $request->method(), 'path' => (string) parse_url($request->url(), PHP_URL_PATH), 'data' => $data];

            if (($request->header('X-Form-Access-Enforce')[0] ?? '') === '1' && (int) ($data['definition_id'] ?? 0) === 502
                && ((int) ($data['system_id'] ?? 0) !== 18 || (int) ($data['column_id'] ?? 0) !== 102)) {
                return Http::response(['code' => 'FORM_ACCESS_SCOPE_MISMATCH', 'message' => 'instance access denied'], 403);
            }

            return $request->method() === 'DELETE'
                ? Http::response(['deleted' => true], 200)
                : Http::response(['items' => [['mongo_instance_id' => 'a']], 'pagination' => ['total' => 1]], 200);
        });
    }

    private function card(): void
    {
        AiFormSemantic::query()->create([
            'company_id' => 7, 'system_app_id' => 18, 'column_id' => 102, 'definition_id' => 502, 'column_key' => 'frm_daily',
            'name' => '生产日报', 'node_type' => 'form', 'card' => [], 'source' => 'generated', 'fingerprint' => 'x', 'stale' => false,
        ]);
    }

    public function test_insight_scoped_queries_carry_the_real_system_and_column(): void
    {
        $this->card();
        $client = new FormsQueryClient(7, 42, 18);
        $access = new FormAccess(canRead: true, createdByUserIds: [42], dataScope: 'self');

        $result = $client->scopedQuery(502, $access, ['page' => 1, 'per_page' => 20]);
        $this->assertSame(1, $result['pagination']['total']);
        $all = $client->scopedAll(502, $access, [], 100);
        $this->assertCount(1, $all['items']);

        foreach ($this->seen as $call) {
            $this->assertSame(18, (int) $call['data']['system_id']);
            $this->assertSame(102, (int) $call['data']['column_id']);
        }
    }

    public function test_unknown_definition_sends_neither_parameter(): void
    {
        // 没有语义卡（查不到栏目）：两个都不带，不传半截
        (new FormsQueryClient(7, 42, 18))->scopedQuery(999, FormAccess::full(), []);

        $this->assertArrayNotHasKey('system_id', $this->seen[0]['data']);
        $this->assertArrayNotHasKey('column_id', $this->seen[0]['data']);
    }

    public function test_demo_instance_delete_carries_the_real_system_and_column(): void
    {
        $this->assertTrue((new TenantWriter(7, 42))->deleteFormInstance(18, 502, str_repeat('a', 24), 102));

        $delete = $this->seen[0];
        $this->assertSame('DELETE', $delete['method']);
        $this->assertSame(18, (int) $delete['data']['system_id']);
        $this->assertSame(102, (int) $delete['data']['column_id']);
    }
}
