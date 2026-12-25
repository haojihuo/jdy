<?php

namespace App\Market\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** 系统关闭与删除（契约 product/60）：企业已把系统删掉（留底中）以后再卸载 */
final class GoneSystemsTest extends MarketTestBase
{
    private function uninstall(callable $states): array
    {
        [, $signed] = $this->release();
        $id = (int) $this->installSigned($signed)->result['installation_id'];
        $sys = (int) DB::table('ins_installations')->find($id)->system_id;
        config(['installer.services.company' => 'http://company.test']);
        Http::fake(['company.test/api/v1/internal/jdy2/system-apps/states' => $states($sys)]);
        $t = $this->run_('uninstall', self::TGT, ['installation_id' => $id, 'uninstall_mode' => 'delete_now']);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('UNINSTALLED', DB::table('ins_installations')->find($id)->status);
        $this->assertSame('succeeded', $t->result['outcome']);
        $this->assertSame(0, DB::table('ins_residuals')->where('status', '<>', 'RESOLVED')->count()); // 收回、放回填写权限会留一条已办完的
        $this->assertSame([], $this->ports->rulesOf(self::TGT)->messages, '系统以外的照常撤');

        return $this->tenants->db(self::TGT)->select('SELECT id FROM system_apps WHERE id = '.$sys);
    }

    public function test_deleted_system_is_left_alone_and_nothing_goes_to_residuals(): void
    {
        $this->assertCount(1, $this->uninstall(fn (int $sys) => Http::response(['closed' => [], 'gone' => [$sys, 9999], 'names' => []])), '不去碰留底中的系统');
    }

    public function test_closed_system_and_unknown_list_uninstall_as_before(): void
    {
        $this->assertSame([], $this->uninstall(fn (int $sys) => Http::response(['closed' => [$sys], 'gone' => [], 'names' => []])));
    }

    public function test_company_service_down_uninstalls_as_before(): void
    {
        $this->assertSame([], $this->uninstall(fn () => Http::response('', 500)));
    }

    /** 卸载时系统里有客户数据 → 进残留；企业后来自己把系统删了，平台点「重试」就算清掉。只关闭没删的不算 */
    public function test_residual_is_resolved_once_company_deleted_the_system(): void
    {
        $id = DB::table('ins_residuals')->insertGetId(['installation_id' => 1, 'task_id' => 1, 'company_id' => self::TGT, 'label' => 'kit:app_created', 'message' => '已有业务数据',
            'entry_json' => json_encode(['op' => 'unknown_for_test', 'app' => 77]), 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        config(['installer.services.company' => 'http://company.test']);
        $gone = [];
        Http::fake(function () use (&$gone) {
            return Http::response(['closed' => [77], 'gone' => $gone, 'names' => []]);
        });
        $retry = fn () => app(\App\Market\Http\MarketController::class)->residualRetry($id, $this->ports, $this->writers)->getData(true)['data'];
        $this->assertSame('OPEN', $retry()['status']);
        $gone = [77];
        $this->assertSame(['id' => (string) $id, 'status' => 'RESOLVED', 'incomplete' => []], $retry());
        $row = DB::table('ins_residuals')->find($id);
        $this->assertSame(['RESOLVED', 2, null], [$row->status, (int) $row->attempts, $row->last_error]);
    }
}
