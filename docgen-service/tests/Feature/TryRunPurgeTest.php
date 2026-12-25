<?php

namespace Tests\Feature;

use App\TryRun\Tables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 只清这一间；对不上、问不到都不删；别家一行不少。 */
class TryRunPurgeTest extends TestCase
{
    use RefreshDatabase;

    private const DLG = 8800000007;

    private mixed $registry = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tryrun.token' => 'ttok', 'docgen.gateway_token' => 'gtok', 'docgen.internal_service_token' => 'itok', 'docgen.company_url' => 'http://company.test']);
        $this->registry = fn () => Http::response(['code' => 'OK', 'data' => ['company_id' => 31, 'delegation_id' => self::DLG, 'status' => 'destroyed']]);
        Http::fake(fn ($r) => ($this->registry)($r));
        Schema::disableForeignKeyConstraints();
        foreach ([31, 32] as $cid) {
            foreach ($this->tables() as $t) {
                $this->row($t, $cid);
            }
        }
    }

    /** @return list<string> */
    private function tables(): array
    {
        return [...Tables::BY_COMPANY, ...array_filter(['df_flow_run_logs', 'df_dataset_fields'], static fn ($t) => Schema::hasTable($t))];
    }

    /** 按表结构凑一行：非空又没默认值的列随便填一个 */
    private function row(string $table, int $cid): void
    {
        $sql = DB::getDriverName() === 'sqlite' ? (string) (DB::selectOne('select sql from sqlite_master where name = ?', [$table])->sql ?? '') : '';
        $v = [];
        foreach (Schema::getColumns($table) as $c) {
            $n = $c['name'];
            if ($n === 'company_id') {
                $v[$n] = $cid;
            } elseif (in_array($n, ['flow_id', 'dataset_id'], true) || ($n === 'id' && in_array($table, ['df_flows', 'df_datasets'], true))) {
                $v[$n] = $cid * 100;
            } elseif (! $c['nullable'] && $c['default'] === null && ! $c['auto_increment']) {
                $v[$n] = match (true) {
                    str_contains($c['type_name'], 'int'), str_contains($c['type_name'], 'numeric') => $cid,
                    str_contains($c['type_name'], 'date'), str_contains($c['type_name'], 'time') => now()->toDateTimeString(),
                    $c['type_name'] === 'enum' => explode("'", $c['type'])[1],
                    default => preg_match('/"'.$n.'" in \\(\'([^\']+)\'/', $sql, $m) === 1 ? $m[1] : (string) $cid,
                };
            }
        }
        DB::table($table)->insert($v);
    }

    private function total(): int
    {
        return array_sum(array_map(static fn ($t) => DB::table($t)->count(), $this->tables()));
    }

    private function purge(int $cid = 31, int $dlg = self::DLG, string $token = 'ttok', string $own = 'gtok')
    {
        return $this->deleteJson('/api/v1/internal/docgen/tryrun-data/'.$cid, ['delegation_id' => $dlg], ['X-TryRun-Token' => $token, 'X-Docgen-Gateway-Token' => $own]);
    }

    public function test_clears_only_this_room_and_can_be_repeated(): void
    {
        $n = count($this->tables());
        $this->assertSame(2 * $n, $this->total());
        $this->purge()->assertOk()->assertJsonPath('data.deleted', $n)->assertJsonPath('data.left', []);
        $this->assertSame($n, $this->total(), '别家一行不少');
        $this->assertSame(1, DB::table('dg_rules')->where('company_id', 32)->count());
        $this->purge()->assertOk()->assertJsonPath('data.deleted', 0);
    }

    /** 导入规则的防重复记录没有过期时间：这一间的清掉，别家的留着；键要和导入那边真写的一致 */
    public function test_the_import_record_without_expiry_is_cleared_too(): void
    {
        $key = new \ReflectionMethod(\App\Market\Http\MarketRulesController::class, 'idemKey');
        $of = static fn (int $cid): string => $key->invoke((new \ReflectionClass(\App\Market\Http\MarketRulesController::class))->newInstanceWithoutConstructor(), $cid, 'abc'.$cid);
        foreach ([31, 32] as $cid) {
            DB::table('dg_rules')->where('company_id', $cid)->update(['config' => json_encode(['_market' => ['pkg_key' => 'dr_1', 'idem' => 'abc'.$cid]])]);
            Cache::forever($of($cid), ['dr_1' => 1]);
        }
        $this->purge(31, 8800000008)->assertStatus(409);
        $this->assertNotNull(Cache::get($of(31)), '对不上时不清');
        $this->purge()->assertOk();
        $this->assertNull(Cache::get($of(31)));
        $this->assertNotNull(Cache::get($of(32)), '别家的留着');
    }

    public function test_refuses_everything_that_does_not_match(): void
    {
        $before = $this->total();
        $ok = ['company_id' => 31, 'delegation_id' => self::DLG, 'status' => 'destroyed'];
        $cases = [
            '还在用' => fn () => Http::response(['data' => ['status' => 'ready'] + $ok]), '委托号不一致' => fn () => Http::response(['data' => ['delegation_id' => 8800000008] + $ok]),
            '答的是别家' => fn () => Http::response(['data' => ['company_id' => 32] + $ok]), '没登记过' => fn () => Http::response(['code' => 'SANDBOX_NOT_FOUND'], 404),
            '登记表读不到' => fn () => Http::response([], 503), '回的不是数据' => fn () => Http::response('<html>', 200), '连不上' => fn ($r) => Http::failedConnection()($r, []),
        ];
        foreach ($cases as $why => $answer) {
            $this->registry = $answer;
            $this->assertContains($this->purge()->status(), [409, 503], $why);
            $this->assertSame($before, $this->total(), $why);
        }
        foreach ([2000000007, 1990000000, 8800499001, 8800000000, 0] as $dlg) {   // 伙伴、市场、号段外
            $this->registry = fn () => Http::response(['data' => ['delegation_id' => $dlg] + $ok]);
            $this->purge(31, $dlg)->assertStatus(409);
        }
        $this->registry = fn () => Http::response(['data' => $ok]);
        foreach (['bad', '', 'itok'] as $t) {
            $this->purge(31, self::DLG, $t)->assertStatus(403);
        }
        foreach (['bad', '', 'ttok'] as $t) {   // 外层只记日志不拦的时候，内部口令不对也要拒
            $this->purge(31, self::DLG, 'ttok', $t)->assertStatus(403);
        }
        config(['tryrun.token' => '']);
        $this->purge(31, self::DLG, '')->assertStatus(403);
        config(['tryrun.token' => 'itok']);
        $this->purge(31, self::DLG, 'itok')->assertStatus(403);
        config(['tryrun.token' => 'gtok']);
        $this->purge(31, self::DLG, 'gtok')->assertStatus(403);
        config(['tryrun.token' => 'ttok', 'docgen.gateway_token' => '', 'docgen.internal_token' => '']);
        $this->purge(31, self::DLG, 'ttok', '')->assertStatus(403);
        $this->assertSame($before, $this->total());
    }

    /** 以后谁加了带企业号的表却没写进名单，这条会失败 */
    public function test_table_list_is_complete(): void
    {
        $all = array_filter(array_column(Schema::getTables(), 'name'), static fn ($t) => Schema::hasColumn($t, 'company_id'));
        $this->assertSame([], array_values(array_diff($all, Tables::BY_COMPANY)));
    }
}
