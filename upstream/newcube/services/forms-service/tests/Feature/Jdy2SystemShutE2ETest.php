<?php

namespace Tests\Feature;

use App\Docgen\DocgenRecordWriter;
use App\Docgen\DocgenWriteRejected;
use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2Billing\FormsQuota;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** jdy2 overlay（契约 product/60 §4.2、§5）：系统关了、删了以后单据写不进去；记录数口径。真实 MySQL + MongoDB 临时库；没给 JDY2_E2E_COMPANY_ID 就跳过。 */
class Jdy2SystemShutE2ETest extends TestCase
{
    private const CONN = TenantConnectionManager::MYSQL_CONNECTION;

    private int $company = 0;

    private int $system = 0;

    private int $column = 0;

    private int $def = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($this->company <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置');
        }
        config(['tenant.enabled' => true, 'jdy2_billing.enabled' => false]);
        Http::preventStrayRequests();
        $push = \Mockery::mock(FormMessagePushService::class);
        $push->shouldReceive('captureAuthorization')->andReturn('');
        $push->shouldReceive('deferAfterInstanceSaved')->andReturnNull();
        $this->app->instance(FormMessagePushService::class, $push);
        $this->assertStringContainsString('tmp', $this->db()->getDatabaseName(), '只许跑在临时库上');
        $this->system = $this->newSystem('仓库');
    }

    private function db(): \Illuminate\Database\Connection
    {
        app(TenantConnectionManager::class)->configureMysql($this->company);

        return DB::connection(self::CONN);
    }

    private function newSystem(string $name): int
    {
        $db = $this->db();
        $now = now();
        $row = ['name' => $name, 'created_at' => $now, 'updated_at' => $now];
        foreach (Schema::connection(self::CONN)->getColumns('system_apps') as $c) { // 必填列补个值，不依赖具体有哪些列
            if (! $c['nullable'] && $c['default'] === null && ! $c['auto_increment'] && ! isset($row[$c['name']])) {
                $row[$c['name']] = str_contains($c['type_name'], 'int') ? 1 : 'x'.bin2hex(random_bytes(4));
            }
        }
        $id = (int) $db->table('system_apps')->insertGetId($row);
        $this->column = (int) $db->table('system_columns')->insertGetId(['system_app_id' => $id, 'parent_id' => null, 'node_type' => 'form', 'name' => 't', 'sort_no' => 1, 'status' => 'active',
            'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $oid = app(TenantMongoWriter::class)->insertDocument($db->getDatabaseName(), 'form_designer_schemas', ['schema' => ['fieldSchema' => [['id' => 'f_a', 'code' => 'a', 'type' => 'input_text', 'label' => '甲']]]]);
        $this->def = (int) $db->table('form_designer_definitions')->insertGetId(['system_id' => $id, 'column_id' => $this->column, 'mongo_object_id' => $oid, 'form_key' => 't_'.$this->column, 'title' => 't',
            'version' => 1, 'status' => 'published', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    }

    private function send(string $method, string $path = '', array $body = []): TestResponse
    {
        $this->flushHeaders();

        return $this->withHeaders(['Authorization' => 'Bearer x', 'X-Company-Id' => (string) $this->company, 'X-User-Id' => '7', 'X-System-Id' => (string) $this->system, 'Accept' => 'application/json'])
            ->json($method, '/api/v1/forms/instances'.$path, ['definition_id' => $this->def] + $body);
    }

    private function create(): TestResponse
    {
        return $this->send('POST', '', ['submit_mode' => 'draft', 'root_values' => ['a' => '1']]);
    }

    private function close(?string $at): void
    {
        $this->db()->table('system_apps')->where('id', $this->system)->update(['closed_at' => $at]);
    }

    private function trash(string $status): void
    {
        $this->db()->table('jdy2_system_trash')->where('system_id', $this->system)->delete();
        $this->db()->table('jdy2_system_trash')->insert(['system_id' => $this->system, 'name' => '仓库', 'snapshot' => '{}', 'deleted_by' => 1, 'deleted_at' => now(), 'expires_at' => now()->addMonths(6), 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_closed_or_deleted_system_takes_no_writes_and_works_again_after_reopen(): void
    {
        $id = (string) $this->create()->assertSuccessful()->json('mongo_instance_id');
        $doc = fn () => $this->db()->table('form_instances_index')->where('mongo_instance_id', $id)->first();
        $before = $doc();
        $rows = $this->db()->table('form_instances_index')->where('system_id', $this->system)->count();
        $writer = app(DocgenRecordWriter::class);

        $shut = function (string $code) use ($id, $doc, $before, $rows, $writer): void {
            $this->create()->assertStatus(409)->assertJsonPath('code', $code);
            $this->send('PATCH', '', ['mongo_instance_id' => $id, 'submit_mode' => 'draft', 'root_values' => ['a' => '2']])->assertStatus(409)->assertJsonPath('code', $code);
            $this->send('DELETE', '', ['mongo_instance_id' => $id])->assertStatus(409)->assertJsonPath('code', $code);
            try {
                $writer->writeRootFields($this->company, $this->system, $this->column, $this->def, $id, ['a' => '3']);
                $this->fail('回写应该被拦');
            } catch (DocgenWriteRejected $e) {
                $this->assertSame(DocgenWriteRejected::NOT_FOUND, $e->reason);
            }
            $this->assertEquals($before, $doc());
            $this->assertSame($rows, $this->db()->table('form_instances_index')->where('system_id', $this->system)->count());
        };

        $this->close(now()->toDateTimeString());
        $shut('SYSTEM_CLOSED');
        $this->trash('KEPT');
        $shut('SYSTEM_DELETED');
        $this->trash('RECOVERED'); // 找回以后仍是已关闭
        $shut('SYSTEM_CLOSED');

        $this->close(null);
        $this->create()->assertSuccessful();
        $this->send('PATCH', '', ['mongo_instance_id' => $id, 'submit_mode' => 'draft', 'root_values' => ['a' => '2']])->assertSuccessful();
        $this->send('DELETE', '', ['mongo_instance_id' => $id])->assertSuccessful();
    }

    public function test_lists_forms_in_other_systems_that_point_to_it(): void
    {
        $target = $this->system;
        $get = fn (int $system) => $this->withHeaders(['X-Company-Id' => (string) $this->company])->getJson("/api/v1/internal/jdy2/system-references?system_id=$system");
        $get($target)->assertOk()->assertExactJson(['count' => 0, 'items' => []]);

        $this->system = $this->newSystem('采购');
        $save = function (int $points): void {
            $oid = app(TenantMongoWriter::class)->insertDocument($this->db()->getDatabaseName(), 'form_designer_schemas',
                ['schema' => ['fieldSchema' => [['id' => 'f_b', 'type' => 'data_select', 'props' => ['linkage' => ['sourceSystemId' => (string) $points]]]]]]);
            $row = (array) $this->db()->table('form_designer_definitions')->where('column_id', $this->column)->orderByDesc('id')->first();
            unset($row['id']);
            $this->db()->table('form_designer_definitions')->insert(['mongo_object_id' => $oid, 'version' => $row['version'] + 1] + $row);
        };
        $save($target);
        $get($target)->assertOk()->assertExactJson(['count' => 1, 'items' => ['采购 / t']]);
        $get($this->system)->assertExactJson(['count' => 0, 'items' => []]);
        $save($this->system); // 改成不引用了：只看最新一版；引用自己系统的不算
        $get($target)->assertExactJson(['count' => 0, 'items' => []]);
        $get($this->system)->assertExactJson(['count' => 0, 'items' => []]);
        $get(0)->assertStatus(422);
    }

    /** 旧数法：所有索引表的行数之和 */
    private function old(): int
    {
        $n = 0;
        foreach (Schema::connection(self::CONN)->getTableListing($this->db()->getDatabaseName(), false) as $t) {
            $n += str_ends_with((string) $t, 'form_instances_index') ? $this->db()->table($t)->count() : 0;
        }

        return $n;
    }

    public function test_record_count_only_drops_deleted_systems(): void
    {
        $this->db()->table('jdy2_system_trash')->delete();
        $this->create()->assertSuccessful();
        $this->create()->assertSuccessful();
        $all = $this->old();
        $this->assertSame($all, FormsQuota::countRecordsNow($this->company));

        $this->close(now()->toDateTimeString()); // 关闭的照旧占
        $this->assertSame($all, FormsQuota::countRecordsNow($this->company));
        foreach (['KEPT', 'PURGING', 'PURGED'] as $s) {
            $this->trash($s);
            $this->assertSame($all - 2, FormsQuota::countRecordsNow($this->company), $s);
        }
        $this->trash('RECOVERED');
        $this->assertSame($all, FormsQuota::countRecordsNow($this->company));

        // 升级了程序、库还没升级：和原来一样
        $this->db()->table('jdy2_system_trash')->delete();
        Schema::connection(self::CONN)->rename('jdy2_system_trash', 'x_trash');
        try {
            $this->assertSame($all, FormsQuota::countRecordsNow($this->company));
            $this->close(null);
            $this->create()->assertSuccessful();
        } finally {
            Schema::connection(self::CONN)->rename('x_trash', 'jdy2_system_trash');
        }
    }
}
