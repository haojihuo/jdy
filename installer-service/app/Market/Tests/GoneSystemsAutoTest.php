<?php

namespace App\Market\Tests;

use App\Market\Support\GoneSystems;
use App\Market\Tests\Support\ScriptedWriters;
use App\Tenant\HttpProductionWriter;
use App\Tenant\WriterFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Jdy2\TenantKit\Merge\ProductionWriter;

/** 系统关闭与删除（契约 product/60）+ 退款自动卸载：客户已删、已关闭的系统，系统自己发起的卸载怎么走 */
final class GoneSystemsAutoTest extends MarketTestBase
{
    /** @return array{0: int, 1: int} 安装编号、系统编号；系统里放一条客户数据 */
    private function ready(bool $rows): array
    {
        [, $signed] = $this->release();
        $id = (int) $this->installSigned($signed)->result['installation_id'];
        $sys = (int) DB::table('ins_installations')->find($id)->system_id;
        config(['installer.services.company' => 'http://company.test']);
        $db = $this->tenants->db(self::TGT);
        $col = (int) $db->first('SELECT id FROM system_columns WHERE system_app_id = ? ORDER BY id DESC LIMIT 1', [$sys])['id'];
        $rows && $db->insert('form_instances_index', ['mongo_instance_id' => 'cust1', 'system_id' => $sys, 'column_id' => $col, 'status' => 'submitted']);

        return [$id, $sys];
    }

    private function auto(int $id): object
    {
        return $this->run_('uninstall', self::TGT, ['installation_id' => $id, 'uninstall_mode' => 'delete_now', 'reason' => '订单退款']);
    }

    private function rows(int $sys): int
    {
        return (int) $this->tenants->db(self::TGT)->first('SELECT COUNT(*) AS n FROM form_instances_index WHERE system_id = ?', [$sys])['n'];
    }

    /** 客户真的删掉系统：system_apps 那一行没了，数据还在留底里 */
    private function dropByCustomer(int $sys): void
    {
        $this->tenants->db(self::TGT)->exec('DELETE FROM system_apps WHERE id = '.$sys);
    }

    public function test_deleted_system_with_data_does_not_block_and_trash_is_untouched(): void
    {
        [$id, $sys] = $this->ready(true);
        $this->dropByCustomer($sys);
        Http::fake(['company.test/*' => Http::response(['closed' => [], 'gone' => [$sys], 'names' => []])]);
        $t = $this->auto($id);
        $this->assertSame(['SUCCEEDED', 'succeeded'], [$t->status, $t->result['outcome'] ?? null], json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([1, 0], [$this->rows($sys), DB::table('ins_residuals')->count()], '留底里的数据不动，也没有残留');
    }

    public function test_deleted_system_when_the_list_is_unknown_still_does_not_block(): void
    {
        [$id, $sys] = $this->ready(true);
        $this->dropByCustomer($sys);
        Http::fake(['company.test/*' => Http::response('', 500)]);
        $t = $this->auto($id);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('UNINSTALLED', DB::table('ins_installations')->find($id)->status);
        $this->assertSame(1, $this->rows($sys), '留底里的数据不动');
    }

    public function test_closed_system_with_data_is_not_deleted(): void
    {
        [$id, $sys] = $this->ready(true);
        Http::fake(['company.test/*' => Http::response(['closed' => [$sys], 'gone' => [], 'names' => []])]);
        $t = $this->auto($id);
        $this->assertSame(['FAILED', 'HAS_DATA'], [$t->status, $t->result['error'] ?? null], json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->rows($sys));
        $this->assertNotNull($this->tenants->db(self::TGT)->first('SELECT id FROM system_apps WHERE id = ?', [$sys]));
    }

    public function test_closed_system_without_data_is_uninstalled(): void
    {
        [$id, $sys] = $this->ready(false);
        Http::fake(['company.test/*' => Http::response(['closed' => [$sys], 'gone' => [], 'names' => []])]);
        $t = $this->auto($id);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertNull($this->tenants->db(self::TGT)->first('SELECT id FROM system_apps WHERE id = ?', [$sys]));
    }

    /** 请求头里点名：只有拿着 undoing 的时候、只给那一家企业、只点碰过的系统；一放手就没有 */
    public function test_undo_systems_are_named_only_while_undoing(): void
    {
        config(['installer.services.company' => 'http://company.test', 'installer.services.undo_token' => 'undo-tok']);
        $seen = [];
        Http::fake(function (Request $r) use (&$seen) {
            $seen[] = [$r->header('X-Company-Id')[0], $r->header('X-Jdy2-Undo-Systems')[0] ?? null, $r->header('X-Installer-Undo-Token')[0] ?? null];

            return Http::response([]);
        });
        $w = fn (int $company) => (new HttpProductionWriter($company, 4321, $this->tenants->db($company), $this->tenants->names()))->publishVersion(5, 6, [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]], 1);
        $w(self::TGT);
        $run = function () use ($w): void {
            $u = GoneSystems::undoing(self::TGT, [['op' => 'app_created', 'app' => 5], ['op' => 'column_created', 'app' => 5, 'col' => 6], ['op' => 'column_created', 'app' => 8, 'col' => 9], ['adapter' => 'message', 'op' => 'x']]);
            $w(self::TGT);
            $w(self::SRC);
            (function () use ($w): void {
                $inner = GoneSystems::undoing(self::TGT, [['app' => 7]]);
                $w(self::TGT);
            })();
            $w(self::TGT);
            throw new \RuntimeException('半路出错');
        };
        try {
            $run();
            $this->fail('应当抛出来');
        } catch (\RuntimeException $e) {
            $this->assertSame('半路出错', $e->getMessage());
        }
        unset($e);
        $w(self::TGT);
        $t = (string) self::TGT;
        $this->assertSame([[$t, null, null], [$t, '5,8', 'undo-tok'], [(string) self::SRC, null, null], [$t, '7', 'undo-tok'], [$t, '5,8', 'undo-tok'], [$t, null, null]], $seen, '专用口令也只在点名时带');
    }

    /** 哪些任务会点名：卸载、把填写权限放回去会；安装不会，做完也不留着 */
    public function test_only_uninstall_and_reopen_name_the_system(): void
    {
        $named = [];
        $this->app->instance(WriterFactory::class, new class($this->tenants, $this->writers, $named) extends WriterFactory
        {
            public function __construct($tenants, private readonly ScriptedWriters $inner, private array &$named)
            {
                parent::__construct($tenants);
            }

            public function make(int $companyId, int $operatorUserId): ProductionWriter
            {
                $this->named[] = GoneSystems::undoHeader($companyId);

                return $this->inner->make($companyId, $operatorUserId);
            }
        });
        [$id, $sys] = $this->ready(false);
        $this->assertSame([null], array_values(array_unique($named)), '安装不点名');
        Http::fake(['company.test/*' => Http::response(['closed' => [$sys], 'gone' => [], 'names' => []])]);
        // 收完就断了：每分钟的命令接着放，也要点名
        $j = json_decode(DB::table('ins_installations')->find($id)->journal_json, true);
        app(\App\Market\Support\ClosedForms::class)->close($this->emu(self::TGT), $j, self::TGT, $id, 1, 4321);
        DB::table('ins_residuals')->update(['updated_at' => now()->subHours(2)]);
        $named = [];
        $this->artisan('installer:market-events');
        $this->assertSame([(string) $sys], array_values(array_unique($named)));
        $this->assertSame('RESOLVED', DB::table('ins_residuals')->value('status'));
        $named = [];
        $this->assertSame('SUCCEEDED', $this->auto($id)->status);
        $this->assertSame([(string) $sys], array_values(array_unique($named)));
        $this->assertNull(GoneSystems::undoHeader(self::TGT));
    }
}
