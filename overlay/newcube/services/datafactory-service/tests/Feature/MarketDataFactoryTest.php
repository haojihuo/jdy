<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * jdy2-market: MG —— 数据工厂市场内部口（E4）：口令、企业头、跨企业、软删与引用拒绝、定时停用→还原精确与幂等。
 *
 * 为什么不用 RefreshDatabase：上游有一条迁移查 information_schema，sqlite 内存库跑不过（基线里 119 个用例就是这么挂的）。
 * 这里在内存库里只建用到的几张表（列取自上游迁移），再跑本包自己的迁移文件。
 */
class MarketDataFactoryTest extends TestCase
{
    private const P = '/api/v1/internal/market/datafactory';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_market.token' => 'mtok']);
        $this->buildSchema();
    }

    /** withHeaders 设的头会留到同一个用例的后续请求上（Laravel 的 defaultHeaders），每次请求前清掉，免得上一次的反代头 / 企业头串过来 */
    private function fresh(): static
    {
        $this->flushHeaders();

        return $this;
    }

    private function h(int $company = 1): array
    {
        return ['X-Market-Internal-Token' => 'mtok', 'X-Company-Id' => (string) $company, 'X-User-Id' => '9', 'X-Service-Name' => 'installer-service'];
    }

    public function test_token_and_company_header_rules(): void
    {
        $paths = [['post', self::P.'/data-sources/delete'], ['post', self::P.'/flows/suspend'], ['post', self::P.'/flows/resume'], ['get', self::P.'/apps/4/objects']];
        foreach ($paths as [$m, $p]) {
            $this->fresh()->json($m, $p, [])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
            $this->fresh()->withHeaders(['X-Market-Internal-Token' => 'bad', 'X-Company-Id' => '1'])->json($m, $p, [])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
            // 通用内部口令代替不了市场口令
            $this->fresh()->withHeaders(['X-Internal-Service-Token' => 'mtok', 'X-Company-Id' => '1'])->json($m, $p, [])->assertStatus(403);
            $this->fresh()->withHeaders(['X-Market-Internal-Token' => 'mtok'])->json($m, $p, [])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
            $this->fresh()->withHeaders(['X-Market-Internal-Token' => 'mtok', 'X-Company-Id' => '0'])->json($m, $p, [])->assertStatus(422);
            // 经反代进来的一律 404
            $this->fresh()->withHeaders($this->h() + ['X-Forwarded-For' => '1.2.3.4'])->json($m, $p, [])->assertStatus(404);
        }
        config(['jdy2_market.token' => '']);
        foreach ($paths as [$m, $p]) {
            $this->fresh()->withHeaders($this->h())->json($m, $p, [])->assertStatus(403)->assertJsonPath('code', 'MARKET_TOKEN_NOT_CONFIGURED');
            $this->fresh()->withHeaders(['X-Market-Internal-Token' => '', 'X-Company-Id' => '1'])->json($m, $p, [])->assertStatus(403);
        }
    }

    public function test_delete_sources_soft_deletes_only_own_company_and_is_idempotent(): void
    {
        $a = $this->source(1, 4, 'cube_4_185');
        $b = $this->source(2, 4, 'cube_4_185'); // 别家企业同编码
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/data-sources/delete', ['source_ids' => [$a, $b, 99999], 'company_id' => 2])
            ->assertOk()->assertJsonPath('code', 'OK')
            ->assertJsonPath('data.deleted', [$a])->assertJsonPath('data.missing', [$b, 99999]);
        $this->assertSame(0, (int) DB::table('df_data_sources')->where('id', $a)->value('status'));
        $this->assertSame(0, (int) DB::table('df_data_source_objects')->where('data_source_id', $a)->value('status'));
        $this->assertSame(0, (int) DB::table('df_data_source_fields')->where('data_source_id', $a)->value('status'));
        $this->assertSame(1, (int) DB::table('df_data_sources')->where('id', $b)->value('status'), 'B 企业的数据源不能被 A 的口令删掉');
        // 重放
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/data-sources/delete', ['source_ids' => [$a]])
            ->assertOk()->assertJsonPath('data.deleted', [])->assertJsonPath('data.already_deleted', [$a]);
    }

    public function test_delete_sources_rejects_when_referenced_and_deletes_nothing(): void
    {
        $s1 = $this->source(1, 4, 'cube_4_1');
        $s2 = $this->source(1, 4, 'cube_4_2');
        $flow = $this->flow(1, 4, 'f1');
        DB::table('df_node_input_config')->insert(['app_id' => 4, 'flow_id' => $flow, 'node_id' => 1, 'data_source_id' => $s2, 'object_id' => 1]);
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/data-sources/delete', ['source_ids' => [$s1, $s2]])
            ->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT')
            ->assertJsonPath('data.references.0.source_id', $s2)->assertJsonPath('data.references.0.flow_id', $flow)
            ->assertJsonPath('data.references.0.flow_name', 'f1');
        $this->assertSame(1, (int) DB::table('df_data_sources')->where('id', $s1)->value('status'), '整批拒绝：没被引用的也不删');
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/data-sources/delete', [])->assertStatus(422);
    }

    public function test_suspend_then_resume_restores_exactly(): void
    {
        $on1 = $this->flow(1, 4, 'on1');
        $on2 = $this->flow(1, 4, 'on2');
        $off = $this->flow(1, 4, 'off');
        $none = $this->flow(1, 4, 'none');
        $other = $this->flow(1, 5, 'other_app');
        $this->schedule($on1, 1, 'every_10m');
        $this->schedule($on2, 1, 'hourly');
        $this->schedule($off, 0, 'every_10m');
        $this->schedule($other, 1, 'every_10m');

        $r = $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/suspend', ['app_id' => 4])->assertOk();
        $this->assertSame([$on1, $on2], array_column($r->json('data.suspended'), 'flow_id'));
        $this->assertSame(['enabled', 'enabled'], array_column($r->json('data.suspended'), 'prev_state'));
        $this->assertEqualsCanonicalizing([['flow_id' => $off, 'state' => 'disabled'], ['flow_id' => $none, 'state' => 'no_schedule']], $r->json('data.skipped'));
        $this->assertSame(0, $this->enabled($on1));
        $this->assertNull(DB::table('df_flow_schedules')->where('flow_id', $on1)->value('next_run_at'));
        $this->assertSame(1, $this->enabled($other), '别的应用的流不动');

        // 重放：同一份清单，状态不变
        $r2 = $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/suspend', ['app_id' => 4])->assertOk();
        $this->assertSame($r->json('data.suspended'), $r2->json('data.suspended'));

        // 还原：installer 把三条都交回来（含原来就关着的 off）——off 不能被打开
        $items = array_merge($r->json('data.suspended'), [['flow_id' => $off, 'prev_state' => 'enabled']]);
        $back = $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/resume', ['items' => $items])->assertOk();
        $this->assertSame([$on1, $on2], array_column($back->json('data.resumed'), 'flow_id'));
        $this->assertSame([['flow_id' => $off, 'reason' => 'not_suspended_by_market']], $back->json('data.skipped'));
        $this->assertSame(1, $this->enabled($on1));
        $this->assertSame(1, $this->enabled($on2));
        $this->assertSame(0, $this->enabled($off));
        $this->assertNotNull(DB::table('df_flow_schedules')->where('flow_id', $on1)->value('next_run_at'));

        // 重复还原：什么都不做
        $again = $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/resume', ['flow_ids' => [$on1, $on2]])->assertOk();
        $this->assertSame([], $again->json('data.resumed'));
        $this->assertSame(0, DB::table('df_market_suspensions')->count());
    }

    public function test_suspend_and_resume_are_company_scoped(): void
    {
        $mine = $this->flow(1, 4, 'mine');
        $theirs = $this->flow(2, 4, 'theirs');
        $this->schedule($mine, 1, 'every_10m');
        $this->schedule($theirs, 1, 'every_10m');

        $r = $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/suspend', ['flow_ids' => [$mine, $theirs]])->assertOk();
        $this->assertSame([$mine], array_column($r->json('data.suspended'), 'flow_id'));
        $this->assertSame([$theirs], $r->json('data.missing'));
        $this->assertSame(1, $this->enabled($theirs));

        // B 企业停自己的流，再试图用 B 的身份还原 A 被停的流：不生效
        $this->fresh()->withHeaders($this->h(2))->postJson(self::P.'/flows/resume', ['flow_ids' => [$mine]])->assertOk()
            ->assertJsonPath('data.resumed', []);
        $this->assertSame(0, $this->enabled($mine));

        // 列表也只看得到自己的
        $list = $this->fresh()->withHeaders($this->h(2))->getJson(self::P.'/apps/4/objects')->assertOk();
        $this->assertSame([$theirs], array_column($list->json('data.flows'), 'id'));
        $mineList = $this->fresh()->withHeaders($this->h(1))->getJson(self::P.'/apps/4/objects')->assertOk();
        $this->assertTrue($mineList->json('data.flows.0.market_suspended'));
        $this->assertFalse($mineList->json('data.flows.0.schedule_enabled'));
    }

    public function test_objects_lists_sources_with_fields_across_app_ids_and_company_scoped(): void
    {
        $a = $this->source(1, 4, 'cube_4_185', ['system_id' => 4, 'column_id' => 185, 'menu_name' => '隐患']);
        $this->source(1, 99, 'cube_4_186');           // ai-service 的 data_factory_app_id 约定
        $this->source(2, 4, 'cube_4_185');            // 别家企业
        DB::table('df_data_source_fields')->insert(['company_id' => 1, 'app_id' => 4, 'data_source_id' => $a, 'field_code' => 'f0', 'sort_no' => -1, 'status' => 1]);
        DB::table('df_data_source_fields')->insert(['company_id' => 1, 'app_id' => 4, 'data_source_id' => $a, 'field_code' => 'gone', 'status' => 0]);
        $this->flow(1, 99, 'ai_flow');

        $r = $this->fresh()->withHeaders($this->h(1))->getJson(self::P.'/objects?app_ids=4,99')->assertOk();
        $this->assertSame(['cube_4_185', 'cube_4_186'], array_column($r->json('data.data_sources'), 'source_code'));
        $this->assertSame(['f0', 'f1'], array_column($r->json('data.data_sources.0.fields'), 'field_code'));
        $this->assertSame([4, 185, '隐患', 'cube_4_185'], [$r->json('data.data_sources.0.system_id'), $r->json('data.data_sources.0.column_id'),
            $r->json('data.data_sources.0.menu_name'), $r->json('data.data_sources.0.dataset_name')]);
        $this->assertSame([99], array_column($r->json('data.flows'), 'app_id'));
        $this->fresh()->withHeaders($this->h(1))->getJson(self::P.'/objects?app_ids=x')->assertStatus(422);
        $this->fresh()->withHeaders($this->h(1))->getJson(self::P.'/objects')->assertStatus(422);
        $this->assertCount(1, $this->fresh()->withHeaders($this->h(2))->getJson(self::P.'/objects?app_ids[]=4&app_ids[]=99')->json('data.data_sources'));
    }

    public function test_delete_sources_by_code_is_limited_to_company_and_app(): void
    {
        $a = $this->source(1, 4, 'cube_4_185');
        $other = $this->source(1, 5, 'cube_4_185');   // 同编码、别的应用
        $b = $this->source(2, 4, 'cube_4_185');
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/data-sources/delete', ['app_id' => 4, 'source_codes' => ['cube_4_185', 'cube_4_999']])
            ->assertOk()->assertJsonPath('data.deleted', [$a])->assertJsonPath('data.missing_codes', ['cube_4_999']);
        $this->assertSame(1, (int) DB::table('df_data_sources')->where('id', $other)->value('status'));
        $this->assertSame(1, (int) DB::table('df_data_sources')->where('id', $b)->value('status'));
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/data-sources/delete', ['source_codes' => ['cube_4_185']])->assertStatus(422);
    }

    public function test_flow_output_fields_and_table(): void
    {
        $f = $this->flow(1, 4, 'out');
        $old = DB::table('df_result_tables')->insertGetId(['company_id' => 1, 'app_id' => 4, 'flow_id' => $f, 'table_name' => 'df_rt_old', 'status' => 1]);
        $rt = DB::table('df_result_tables')->insertGetId(['company_id' => 1, 'app_id' => 4, 'flow_id' => $f, 'table_name' => 'df_rt_1_4_x', 'status' => 1]);
        DB::table('df_result_table_fields')->insert([
            ['result_table_id' => $rt, 'field_code' => 'id', 'field_name' => 'id', 'field_type' => 'number', 'sort_no' => 0],
            ['result_table_id' => $rt, 'field_code' => 'lvl', 'field_name' => '等级', 'field_type' => 'text', 'sort_no' => 1],
            ['result_table_id' => $rt, 'field_code' => 'amt', 'field_name' => '', 'field_type' => 'number', 'sort_no' => 2],
            ['result_table_id' => $old, 'field_code' => 'stale', 'field_name' => 'x', 'field_type' => 'text', 'sort_no' => 0],
        ]);
        $this->fresh()->withHeaders($this->h(1))->getJson(self::P.'/flows/'.$f.'/output')->assertOk()
            ->assertJsonPath('data.table', 'df_rt_1_4_x')->assertJsonPath('data.materialized', false)
            ->assertJsonPath('data.fields', [['fieldId' => 'lvl', 'fieldName' => '等级', 'fieldType' => 'text'], ['fieldId' => 'amt', 'fieldName' => 'amt', 'fieldType' => 'number']]);
        $this->fresh()->withHeaders($this->h(2))->getJson(self::P.'/flows/'.$f.'/output')->assertStatus(404);
        $bare = $this->flow(1, 4, 'unpublished');
        $this->fresh()->withHeaders($this->h(1))->getJson(self::P.'/flows/'.$bare.'/output')->assertOk()
            ->assertJsonPath('data.table', null)->assertJsonPath('data.fields', []);
    }

    public function test_delete_flows_only_own_company_and_app(): void
    {
        $mine = $this->flow(1, 4, 'mine');
        $otherApp = $this->flow(1, 5, 'other_app');
        $theirs = $this->flow(2, 4, 'theirs');
        DB::table('df_market_suspensions')->insert(['company_id' => 1, 'app_id' => 4, 'flow_id' => $mine, 'prev_state' => 'enabled']);
        $calls = [];
        $this->app->instance(\App\Market\MarketDataFactoryOps::DELETE_FLOW_BINDING, function (...$a) use (&$calls) {
            $calls[] = $a;
        });
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/delete', ['app_id' => 4, 'flow_ids' => [$mine, $otherApp, $theirs]])
            ->assertOk()->assertJsonPath('data.deleted', [$mine])->assertJsonPath('data.missing', [$otherApp, $theirs]);
        $this->assertSame([[4, $mine, 1, 9, true]], $calls);
        $this->assertSame(0, DB::table('df_market_suspensions')->count());
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/delete', ['flow_ids' => [$mine]])->assertStatus(422);
    }

    public function test_suspend_requires_scope(): void
    {
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/suspend', [])->assertStatus(422);
        $this->fresh()->withHeaders($this->h(1))->postJson(self::P.'/flows/resume', [])->assertStatus(422);
    }

    // ---------------------------------------------------------------- fixtures ----------------------------------------------------------------

    private function enabled(int $flowId): int
    {
        return (int) DB::table('df_flow_schedules')->where('flow_id', $flowId)->value('is_enabled');
    }

    private function source(int $company, int $app, string $code, array $config = []): int
    {
        $id = DB::table('df_data_sources')->insertGetId([
            'company_id' => $company, 'app_id' => $app, 'source_code' => $code, 'source_name' => $code, 'source_type' => 'cube_menu',
            'source_category' => 'platform', 'connection_type' => 'api', 'config_json' => json_encode($config ?: new \stdClass, JSON_UNESCAPED_UNICODE), 'status' => 1,
        ]);
        DB::table('df_data_source_objects')->insert(['company_id' => $company, 'app_id' => $app, 'data_source_id' => $id, 'object_code' => 'cube_main', 'status' => 1]);
        DB::table('df_data_source_fields')->insert(['company_id' => $company, 'app_id' => $app, 'data_source_id' => $id, 'field_code' => 'f1', 'sort_no' => 1, 'status' => 1]);

        return $id;
    }

    private function flow(int $company, int $app, string $name): int
    {
        return DB::table('df_flows')->insertGetId(['company_id' => $company, 'app_id' => $app, 'flow_code' => $name, 'flow_name' => $name, 'status' => 1]);
    }

    private function schedule(int $flowId, int $enabled, string $preset): void
    {
        $f = DB::table('df_flows')->where('id', $flowId)->first();
        DB::table('df_flow_schedules')->insert([
            'company_id' => $f->company_id, 'app_id' => $f->app_id, 'flow_id' => $flowId, 'is_enabled' => $enabled, 'preset_key' => $preset,
            'next_run_at' => $enabled ? now()->addMinutes(3) : null,
        ]);
    }

    private function buildSchema(): void
    {
        $ts = function (Blueprint $t): void {
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        };
        Schema::create('df_data_sources', function (Blueprint $t) use ($ts) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('app_id');
            $t->string('source_code', 64);
            $t->string('source_name', 128);
            $t->string('source_type', 32);
            $t->string('source_category', 32);
            $t->string('connection_type', 32);
            $t->text('config_json');
            $t->tinyInteger('status')->default(1);
            $t->unsignedBigInteger('updated_by')->nullable();
            $ts($t);
        });
        foreach (['df_data_source_objects', 'df_data_source_fields'] as $name) {
            Schema::create($name, function (Blueprint $t) use ($ts) {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable();
                $t->unsignedBigInteger('app_id');
                $t->unsignedBigInteger('data_source_id');
                $t->string('object_code', 64)->nullable();
                $t->string('field_code', 64)->nullable();
                $t->string('field_name', 128)->nullable();
                $t->string('field_type', 32)->nullable();
                $t->integer('sort_no')->default(0);
                $t->tinyInteger('status')->default(1);
                $ts($t);
            });
        }
        Schema::create('df_flows', function (Blueprint $t) use ($ts) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('app_id');
            $t->string('flow_code', 64);
            $t->string('flow_name', 128);
            $t->tinyInteger('status')->default(1);
            $ts($t);
        });
        Schema::create('df_flow_schedules', function (Blueprint $t) use ($ts) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('app_id');
            $t->unsignedBigInteger('flow_id');
            $t->tinyInteger('is_enabled')->default(0);
            $t->string('preset_key', 64)->nullable();
            $t->string('cron_expression', 128)->nullable();
            $t->dateTime('next_run_at')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $ts($t);
        });
        Schema::create('df_node_input_config', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('app_id');
            $t->unsignedBigInteger('flow_id');
            $t->unsignedBigInteger('node_id');
            $t->unsignedBigInteger('data_source_id');
            $t->unsignedBigInteger('object_id');
        });
        Schema::create('df_result_tables', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('app_id');
            $t->unsignedBigInteger('flow_id');
            $t->string('table_name', 128);
            $t->tinyInteger('status')->default(1);
            $t->dateTime('last_update_time')->nullable();
        });
        Schema::create('df_result_table_fields', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('result_table_id');
            $t->string('field_code', 64);
            $t->string('field_name', 128)->nullable();
            $t->string('field_type', 32)->nullable();
            $t->integer('sort_no')->default(0);
        });
        (require base_path('database/migrations/2026_12_11_000001_create_df_market_suspensions_table.php'))->up();
    }
}
