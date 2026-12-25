<?php

namespace Tests\Unit\Jdy2Billing;

use App\Http\Middleware\Jdy2BillingExternalSource;
use App\Models\DfExternalConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExternalSourceTest extends TestCase
{
    private string $conn;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_billing.enabled' => true, 'jdy2_billing.url' => 'http://billing.test', 'jdy2_billing.token' => 't', 'jdy2_billing.cache_ttl' => 0]);
        $m = new DfExternalConnection;
        $this->conn = $m->getConnectionName() ?? (string) config('database.default');
        config(["database.connections.{$this->conn}.driver" => 'sqlite', "database.connections.{$this->conn}.database" => ':memory:']);
        DB::purge($this->conn);
        Schema::connection($this->conn)->create($m->getTable(), function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
        });
    }

    private function plan(?int $value, int $check = 403, bool $down = false): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            '*/entitlements/*' => $down ? Http::response([], 503) : Http::response(['code' => 'OK', 'data' => ['exempt' => false, 'enforce' => true, 'meters' => [], 'features' => $value === null ? [] : ['f_df_external' => $value]]]),
            '*/check' => $check === 200 ? Http::response(['code' => 'OK', 'data' => ['allowed' => true]]) : Http::response(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '当前版本没有开通这个功能', 'data' => ['feature' => 'f_df_external', 'upgrade_to' => 'BASIC']], $check),
        ]);
    }

    private function hit(string $uri)
    {
        return $this->withHeaders(['X-Company-Id' => '7'])->postJson('/'.str_replace('{jobId}', '1', $uri), []);
    }

    public function test_free_plan_cannot_create_any_external_source(): void
    {
        $this->plan(0);
        foreach (Jdy2BillingExternalSource::URIS as $uri) {
            $r = $this->hit($uri);
            $this->assertSame(403, $r->status(), $uri);
            $r->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN')->assertJsonPath('message', '连接外部数据库、上传文件建数据集，企业基础版起可用')->assertJsonPath('data.upgrade_to', 'BASIC');
        }
        $this->withHeaders(['X-Company-Id' => '7'])->getJson('/api/v1/connections/access')->assertOk()->assertJsonPath('data.allowed', false);
    }

    public function test_paid_plan_missing_switch_unenforced_and_billing_down_are_let_through(): void
    {
        foreach ([[1, 403, false], [null, 403, false], [0, 200, false], [0, 403, true]] as [$v, $check, $down]) {
            $this->plan($v, $check, $down);
            foreach (Jdy2BillingExternalSource::URIS as $uri) {
                $this->assertNotSame(403, $this->hit($uri)->status(), $uri.' '.json_encode([$v, $check, $down]));
            }
            $this->withHeaders(['X-Company-Id' => '7'])->getJson('/api/v1/connections/access')->assertJsonPath('data.allowed', true);
        }
    }

    public function test_existing_sources_stay_usable_and_form_sources_are_never_touched(): void
    {
        DB::connection($this->conn)->table((new DfExternalConnection)->getTable())->insert(['company_id' => 7]);
        $this->plan(0);
        $this->assertNotSame(403, $this->hit('api/v1/connections/test')->status());   // 改已有连接要能测
        $this->assertSame(403, $this->hit('api/v1/connections')->status());
        $guarded = [];
        foreach (app('router')->getRoutes() as $route) {
            if (in_array(Jdy2BillingExternalSource::class, $route->gatherMiddleware(), true)) {
                $guarded[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }
        sort($guarded);
        $want = array_map(static fn ($u) => 'POST '.$u, Jdy2BillingExternalSource::URIS);
        sort($want);
        $this->assertSame($want, $guarded);   // 看、改、删、运行、用本企业表单当数据源都没挂
    }
}
