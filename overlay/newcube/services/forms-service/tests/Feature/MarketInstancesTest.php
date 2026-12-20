<?php

namespace Tests\Feature;

use App\Market\MarketInstanceStore;
use App\Market\MarketRejected;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * jdy2-market: MG —— 表单市场内部口（E6 数据迁移 bulk-patch / revert、示例数据 demo-seed / demo-purge）。
 *
 * 企业库（MySQL 索引表 + Mongo 正文）那一层在测试环境里没有 Mongo：照本服务现有测试的做法（Jdy2DelegationInstancesTest
 * mock 掉 FormInstanceService），这里 mock 掉 MarketInstanceStore，只测控制器的鉴权、企业隔离、幂等、迁移日志与回滚、
 * 示例数据登记与清空；登记表在 sqlite 内存库里用本包的迁移文件建。MarketInstanceStore::rootFields 是纯函数，单独测。
 */
class MarketInstancesTest extends TestCase
{
    private const P = '/api/v1/internal/market/instances';

    private const ID1 = 'aaaaaaaaaaaaaaaaaaaaaaa1';

    private const ID2 = 'aaaaaaaaaaaaaaaaaaaaaaa2';

    private const SCOPE = [
        'definition_id' => 900, 'column_id' => 185, 'mongo_object_id' => 'bbbbbbbbbbbbbbbbbbbbbbbb',
        'fields' => ['title' => 'input_text', 'qty' => 'number', 'ro' => 'input_text'], 'subforms' => ['sub1' => true],
        'ids' => ['fld_t' => 'title', 'fld_q' => 'qty', 'fld_r' => 'ro'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_market.token' => 'mtok']);
        (require base_path('database/migrations/2026_12_11_000001_create_market_instance_tables.php'))->up();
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

    private function patchBody(array $over = []): array
    {
        return $over + [
            'system_id' => 4, 'definition_id' => 900, 'migration_id' => 'mig-1', 'idempotency_key' => 'idem-bulk-0001',
            'patches' => [
                ['instance_id' => self::ID1, 'set' => ['title' => 'NEW', 'qty' => 1]],
                ['instance_id' => self::ID2, 'set' => ['qty' => 5]],
            ],
        ];
    }

    public function test_token_and_company_header_rules(): void
    {
        $this->mock(MarketInstanceStore::class, fn ($m) => $m->shouldNotReceive('scope', 'readRoots', 'writeRoots', 'insertDemo', 'softDeleteDemo', 'listPage'));
        $paths = [self::P.'/bulk-patch', self::P.'/bulk-patch/mig-1/revert', self::P.'/demo-seed', self::P.'/demo-purge', self::P.'/query'];
        foreach ($paths as $p) {
            $this->fresh()->postJson($p, [])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
            $this->fresh()->withHeaders(['X-Market-Internal-Token' => 'nope', 'X-Company-Id' => '1'])->postJson($p, [])->assertStatus(403);
            // docgen 的内部口令代替不了市场口令
            $this->fresh()->withHeaders(['X-Docgen-Internal-Token' => 'mtok', 'X-Company-Id' => '1'])->postJson($p, [])->assertStatus(403);
            $this->fresh()->withHeaders(['X-Market-Internal-Token' => 'mtok'])->postJson($p, [])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
            $this->fresh()->withHeaders(['X-Market-Internal-Token' => 'mtok', 'X-Company-Id' => 'abc'])->postJson($p, [])->assertStatus(422);
            $this->fresh()->withHeaders($this->h() + ['X-Real-IP' => '8.8.8.8'])->postJson($p, [])->assertStatus(404);
        }
        config(['jdy2_market.token' => '']);
        foreach ($paths as $p) {
            $this->fresh()->withHeaders($this->h())->postJson($p, [])->assertStatus(403)->assertJsonPath('code', 'MARKET_TOKEN_NOT_CONFIGURED');
        }
    }

    public function test_bulk_patch_logs_old_and_new_and_replays(): void
    {
        $this->mock(MarketInstanceStore::class, function ($m) {
            // 企业只认头里的 1，请求体里的 company_id=2 不采信
            $m->shouldReceive('scope')->once()->with(1, 4, 900, null)->andReturn(self::SCOPE);
            $m->shouldReceive('readRoots')->once()->with(1, 4, 185, [self::ID1, self::ID2])
                ->andReturn([self::ID1 => ['title' => 'old', 'qty' => 1], self::ID2 => ['title' => 'x']]);
            $m->shouldReceive('writeRoots')->once()->with(1, 4, 185, self::ID1, ['title' => 'NEW']);
            $m->shouldReceive('writeRoots')->once()->with(1, 4, 185, self::ID2, ['qty' => 5]);
        });

        $r = $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $this->patchBody(['company_id' => 2]))->assertOk()
            ->assertJsonPath('code', 'OK')->assertJsonPath('data.applied', [self::ID1, self::ID2])
            ->assertJsonPath('data.logged_fields', 2)->assertJsonPath('data.replayed', false);
        $this->assertSame([], $r->json('data.unchanged'));

        $logs = DB::table('market_instance_patch_logs')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame([1, 'mig-1', self::ID1, 'title', '"old"', '"NEW"', 9, 'installer-service'],
            [(int) $logs[0]->company_id, $logs[0]->migration_id, $logs[0]->instance_id, $logs[0]->field_code, $logs[0]->old_value, $logs[0]->new_value, (int) $logs[0]->operator_id, $logs[0]->service_name]);
        $this->assertFalse((bool) $logs[1]->had_old, 'qty 原来不在 ID2 上');
        $this->assertNull($logs[1]->old_value);

        // 同一个 idempotency_key 重放：返回第一次的结果，不再写（mock 的 once 会兜住）
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $this->patchBody())->assertOk()
            ->assertJsonPath('data.replayed', true)->assertJsonPath('data.applied', [self::ID1, self::ID2]);
        $this->assertSame(2, DB::table('market_instance_patch_logs')->count());

        // 别家企业用同一个键：是它自己的新请求，不会拿到 1 号企业的结果
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('scope')->once()->with(2, 4, 900, null)->andThrow(new MarketRejected(404, 'NOT_FOUND', 'no def'));
        });
        $this->fresh()->withHeaders($this->h(2))->postJson(self::P.'/bulk-patch', $this->patchBody())->assertStatus(404);
    }

    public function test_bulk_patch_is_all_or_nothing_on_missing_record_and_unknown_field(): void
    {
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('scope')->andReturn(self::SCOPE);
            $m->shouldReceive('readRoots')->andReturn([self::ID1 => ['title' => 'old']]);
            $m->shouldNotReceive('writeRoots');
        });
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $this->patchBody())->assertStatus(404)
            ->assertJsonPath('code', 'NOT_FOUND')->assertJsonPath('data.missing', [self::ID2]);
        $this->assertSame(0, DB::table('market_instance_patch_logs')->count());
        $this->assertSame(0, DB::table('market_instance_ops')->count(), '没做成的占位要撤掉，同一个键可以再来');

        $body = $this->patchBody(['patches' => [['instance_id' => self::ID1, 'set' => ['nope' => 1]]]]);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $body)->assertStatus(422);
        $body = $this->patchBody(['patches' => [['instance_id' => self::ID1, 'set' => ['a.b' => 1]]]]);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $body)->assertStatus(422);
        $body = $this->patchBody(['patches' => array_fill(0, 501, ['instance_id' => self::ID1, 'set' => ['title' => 1]])]);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $body)->assertStatus(422);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $this->patchBody(['idempotency_key' => null]))->assertStatus(422);
    }

    public function test_write_failure_rolls_back_that_records_log_and_returns_503(): void
    {
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('scope')->andReturn(self::SCOPE);
            $m->shouldReceive('readRoots')->andReturn([self::ID1 => ['title' => 'old'], self::ID2 => []]);
            $m->shouldReceive('writeRoots')->with(1, 4, 185, self::ID1, Mockery::any())->once();
            $m->shouldReceive('writeRoots')->with(1, 4, 185, self::ID2, Mockery::any())->once()->andThrow(new \RuntimeException('mongo down'));
        });
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $this->patchBody())->assertStatus(503)
            ->assertJsonPath('code', 'UPSTREAM_UNAVAILABLE')->assertJsonPath('data.applied', [self::ID1]);
        $this->assertSame([self::ID1], DB::table('market_instance_patch_logs')->pluck('instance_id')->unique()->values()->all());
        $this->assertSame(0, DB::table('market_instance_ops')->count());
    }

    public function test_revert_restores_earliest_old_value_skips_conflicts_and_is_company_scoped(): void
    {
        $this->seedLog(1, self::ID1, 'title', true, 'orig', 'step1');
        $this->seedLog(1, self::ID1, 'title', true, 'step1', 'step2');   // 同一次迁移分两批改了同一个字段：回到最早的 orig
        $this->seedLog(1, self::ID2, 'qty', false, null, 5);
        $this->seedLog(2, self::ID1, 'title', true, 'b-orig', 'b-new');  // 别家企业同一个迁移号

        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('readRoots')->once()->with(1, 4, 185, [self::ID1, self::ID2])
                ->andReturn([self::ID1 => ['title' => 'step2'], self::ID2 => ['qty' => 7]]);  // ID2 迁移后被人改过
            $m->shouldReceive('writeRoots')->once()->with(1, 4, 185, self::ID1, ['title' => 'orig']);
        });
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch/mig-1/revert', [])->assertOk()
            ->assertJsonPath('data.reverted', [['instance_id' => self::ID1, 'fields' => ['title']]])
            ->assertJsonPath('data.conflicts', [['instance_id' => self::ID2, 'field_code' => 'qty', 'reason' => 'changed_after_migration']]);
        $this->assertSame(2, DB::table('market_instance_patch_logs')->where('company_id', 1)->where('state', 'reverted')->count());
        $this->assertSame('applied', DB::table('market_instance_patch_logs')->where('company_id', 2)->value('state'), 'B 企业的日志不动');

        // force：迁移前没有这个键 → 写回 null
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('readRoots')->once()->with(1, 4, 185, [self::ID2])->andReturn([self::ID2 => ['qty' => 7]]);
            $m->shouldReceive('writeRoots')->once()->with(1, 4, 185, self::ID2, ['qty' => null]);
        });
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch/mig-1/revert', ['force' => true])->assertOk()
            ->assertJsonPath('data.conflicts', []);

        // 再来一次：没有可回滚的，什么都不写
        $this->mock(MarketInstanceStore::class, fn ($m) => $m->shouldNotReceive('readRoots', 'writeRoots'));
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch/mig-1/revert', [])->assertOk()->assertJsonPath('data.reverted', []);
        // 3 号企业看不到任何人的迁移
        $this->fresh()->withHeaders($this->h(3))->postJson(self::P.'/bulk-patch/mig-1/revert', ['force' => true])->assertOk()->assertJsonPath('data.reverted', []);
    }

    public function test_demo_seed_registers_rows_and_purge_is_tag_and_company_scoped(): void
    {
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('scope')->once()->with(1, 4, null, 185)->andReturn(self::SCOPE);
            $m->shouldReceive('insertDemo')->once()
                ->withArgs(fn ($c, $s, $scope, $uid, $status, $tag, $rows, $cb) => $c === 1 && $s === 4 && $uid === 9 && $status === 'submitted'
                    && $tag === 'market-demo:ins42' && count($rows) === 2 && $rows[1]['subforms'] === ['sub1' => [['c1' => 'v']]])
                ->andReturnUsing(function ($c, $s, $scope, $uid, $status, $tag, $rows, $cb) {
                    $cb(self::ID1);
                    $cb(self::ID2);
                });
        });
        $body = [
            'system_id' => 4, 'column_id' => 185, 'tag' => 'market-demo:ins42', 'idempotency_key' => 'seed-key-0001',
            'rows' => [['data' => ['title' => 'demo 1', 'qty' => 3]], ['data' => ['title' => 'demo 2'], 'subforms' => ['sub1' => [['c1' => 'v']]]]],
        ];
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-seed', $body)->assertOk()
            ->assertJsonPath('data.inserted', [self::ID1, self::ID2])->assertJsonPath('data.count', 2);
        // 幂等重放
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-seed', $body)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame(2, DB::table('market_demo_instances')->where('company_id', 1)->where('state', 'active')->count());

        // 别家企业清同一个标签：什么都不动
        $this->mock(MarketInstanceStore::class, fn ($m) => $m->shouldNotReceive('softDeleteDemo'));
        $this->fresh()->withHeaders($this->h(2))->postJson(self::P.'/demo-purge', ['tag' => 'market-demo:ins42'])->assertOk()->assertJsonPath('data.purged', 0);

        // 本企业清空：主单标签对不上的那条（ID2）不删
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('softDeleteDemo')->once()->with(1, 4, [self::ID1, self::ID2], 'market-demo:ins42')->andReturn([self::ID1]);
        });
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-purge', ['tag' => 'market-demo:ins42'])->assertOk()
            ->assertJsonPath('data.purged', 1)->assertJsonPath('data.skipped', [self::ID2]);
        $this->assertSame('purged', DB::table('market_demo_instances')->where('instance_id', self::ID1)->value('state'));
    }

    public function test_demo_seed_validation(): void
    {
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('scope')->andReturn(self::SCOPE);
            $m->shouldNotReceive('insertDemo');
        });
        $base = ['system_id' => 4, 'definition_id' => 900, 'tag' => 'market-demo:x1', 'rows' => [['data' => ['title' => 'a']]]];
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-seed', ['tag' => 'customer:x'] + $base)->assertStatus(422);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-seed', ['rows' => array_fill(0, 501, ['data' => ['title' => 'a']])] + $base)->assertStatus(422);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-seed', ['rows' => [['data' => ['unknown' => 1]]]] + $base)->assertStatus(422);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-seed', ['rows' => [['data' => [], 'subforms' => ['nosuch' => [['a' => 1]]]]]] + $base)->assertStatus(422);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-seed', ['status' => 'approved'] + $base)->assertStatus(422);
        $this->assertSame(0, DB::table('market_demo_instances')->count());
    }

    public function test_root_fields_skips_subform_children(): void
    {
        [$fields, $subforms, $ids] = MarketInstanceStore::rootFields([
            ['id' => 'f1', 'code' => 'title', 'type' => 'input_text'],
            ['id' => 'tab', 'type' => 'tabs'],
            ['id' => 'f2', 'code' => 'in_tab', 'type' => 'number', 'parentId' => 'tab'],
            ['id' => 'sub1', 'code' => 'sub1', 'type' => 'subform'],
            ['id' => 'c1', 'code' => 'cell', 'type' => 'input_text', 'parentId' => 'sub1'],
        ]);
        $this->assertSame(['title' => 'input_text', 'in_tab' => 'number'], $fields);
        $this->assertSame(['sub1' => true], $subforms);
        $this->assertSame(['f1' => 'title', 'f2' => 'in_tab'], $ids);
    }

    public function test_bulk_patch_accepts_kit_shape_keyed_by_field_id(): void
    {
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('scope')->once()->with(1, 4, null, 185)->andReturn(self::SCOPE);
            $m->shouldReceive('readRoots')->once()->andReturn([self::ID1 => ['title' => 'old', 'qty' => 2], self::ID2 => ['qty' => 3]]);
            $m->shouldReceive('writeRoots')->once()->with(1, 4, 185, self::ID1, ['title' => 'NEW']);
        });
        $body = ['system_id' => 4, 'column_id' => 185, 'key_by' => 'id', 'migration_id' => 'up-7', 'idempotency_key' => 'idem-kit-0001',
            'patches' => [['id' => self::ID1, 'values' => ['fld_t' => 'NEW', 'fld_q' => 2]], ['id' => self::ID2, 'values' => ['fld_q' => 3]]]];
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $body)->assertOk()
            ->assertJsonPath('data.changed', 1)->assertJsonPath('data.applied', [self::ID1])->assertJsonPath('data.unchanged', [self::ID2]);
        $this->assertSame('title', DB::table('market_instance_patch_logs')->value('field_code'));

        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('scope')->andReturn(self::SCOPE);
            $m->shouldNotReceive('writeRoots');
        });
        $body['idempotency_key'] = 'idem-kit-0002';
        $body['patches'] = [['id' => self::ID1, 'values' => ['fld_nope' => 1]]];
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/bulk-patch', $body)->assertStatus(422);
    }

    public function test_query_pages_by_field_id_and_raw_with_subforms(): void
    {
        $page = ['items' => [['id' => self::ID1, 'root_values' => ['title' => 'a', 'qty' => 1, 'ro' => 'x']], ['id' => self::ID2, 'root_values' => ['title' => 'b']]], 'next' => '57'];
        $this->mock(MarketInstanceStore::class, function ($m) use ($page) {
            $m->shouldReceive('scope')->once()->with(1, 4, null, 185)->andReturn(self::SCOPE);
            $m->shouldReceive('listPage')->once()->with(1, 4, 185, 12, 2, false)->andReturn($page);
        });
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/query', ['system_id' => 4, 'column_id' => 185, 'field_ids' => ['fld_t', 'fld_q', 'fld_gone'], 'key_by' => 'id', 'cursor' => '12', 'limit' => 2, 'company_id' => 2])
            ->assertOk()->assertJsonPath('data.next', '57')
            ->assertJsonPath('data.items', [['id' => self::ID1, 'values' => ['fld_t' => 'a', 'fld_q' => 1]], ['id' => self::ID2, 'values' => ['fld_t' => 'b']]]);

        $raw = ['items' => [['id' => self::ID1, 'root_values' => ['title' => 'a'], 'subform_values' => ['sub1' => [['c1' => 'v']]]]], 'next' => null];
        $this->mock(MarketInstanceStore::class, function ($m) use ($raw) {
            $m->shouldNotReceive('scope');
            $m->shouldReceive('listPage')->once()->with(2, 4, 185, 0, 200, true)->andReturn($raw);
        });
        $this->fresh()->withHeaders($this->h(2))->postJson(self::P.'/query', ['system_id' => 4, 'column_id' => 185, 'with_subforms' => true])
            ->assertOk()->assertJsonPath('data.items', $raw['items'])->assertJsonPath('data.next', null);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/query', ['system_id' => 4, 'column_id' => 185, 'limit' => 501])->assertStatus(422);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/query', ['system_id' => 4, 'column_id' => 185, 'cursor' => 'abc'])->assertStatus(422);
    }

    public function test_demo_seed_single_row_kit_shape_and_delete_by_instance_id(): void
    {
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('scope')->once()->with(1, 4, 900, 185)->andReturn(self::SCOPE);
            $m->shouldReceive('insertDemo')->once()
                ->withArgs(fn ($c, $s, $scope, $uid, $status, $tag, $rows) => $rows === [['data' => ['title' => 't'], 'subforms' => ['sub1' => [['c1' => 1]]]]])
                ->andReturnUsing(fn (...$a) => $a[7](self::ID1));
        });
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-seed', [
            'system_id' => 4, 'column_id' => 185, 'definition_id' => 900, 'tag' => 'market-demo:ins9',
            'rows' => [['root_values' => ['title' => 't'], 'subform_values' => ['sub1' => [['c1' => 1]]]]],
        ])->assertOk()->assertJsonPath('data.inserted.0', self::ID1);

        // 别家企业按记录号删：不是它登记的，不动
        $this->mock(MarketInstanceStore::class, fn ($m) => $m->shouldNotReceive('softDeleteDemo'));
        $this->fresh()->withHeaders($this->h(2))->postJson(self::P.'/demo-purge', ['instance_ids' => [self::ID1]])->assertOk()
            ->assertJsonPath('data.purged', 0)->assertJsonPath('data.not_found', [self::ID1]);

        // 本企业按记录号删一条；企业自己的记录（没登记过的 ID2）不碰
        $this->mock(MarketInstanceStore::class, function ($m) {
            $m->shouldReceive('softDeleteDemo')->once()->with(1, 4, [self::ID1], 'market-demo:ins9')->andReturn([self::ID1]);
        });
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-purge', ['instance_ids' => [self::ID1, self::ID2], 'system_id' => 4, 'column_id' => 185])->assertOk()
            ->assertJsonPath('data.purged', 1)->assertJsonPath('data.not_found', [self::ID2]);
        $this->fresh()->withHeaders($this->h())->postJson(self::P.'/demo-purge', [])->assertStatus(422);
    }

    private function seedLog(int $company, string $id, string $code, bool $had, mixed $old, mixed $new): void
    {
        DB::table('market_instance_patch_logs')->insert([
            'company_id' => $company, 'migration_id' => 'mig-1', 'system_id' => 4, 'column_id' => 185, 'definition_id' => 900,
            'instance_id' => $id, 'field_code' => $code, 'had_old' => $had, 'old_value' => $had ? json_encode($old) : null,
            'new_value' => json_encode($new), 'state' => 'applied', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
