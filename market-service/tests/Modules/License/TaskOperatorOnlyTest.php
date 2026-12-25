<?php

namespace Tests\Modules\License;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 升级没成的提示里，带员工名字的那句只给点升级的人看；同企业别的人看到不带名字的，别的企业看不到 */
class TaskOperatorOnlyTest extends TestCase
{
    private const PLAIN = '「安全看板」的可见名单里有 1 位已冻结的员工。';

    private const NAMED = '「安全看板」的可见名单里有 1 位已冻结的员工（员工72）。';

    private function task(array $result): void
    {
        DB::table('lic_tasks')->insert(['task_id' => '88', 'task_type' => 'upgrade', 'company_id' => 5, 'license_id' => 1, 'idempotency_key' => 'u88', 'status' => 'FAILED', 'created_by' => 10, 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => ['task_id' => '88', 'status' => 'FAILED', 'error' => 'UPGRADE_FROZEN_MEMBER', 'logs' => [], 'result' => $result]])]);
    }

    /** @return array<string, array{int, string, string}> */
    public static function people(): array
    {
        return ['点升级的人' => [10, 'super_admin', self::NAMED], '别的超管' => [11, 'super_admin', self::PLAIN], '管理员' => [12, 'admin', self::PLAIN], '普通员工' => [13, 'member', self::PLAIN]];
    }

    #[DataProvider('people')]
    public function test_names_go_to_the_operator_only(int $user, string $level, string $want): void
    {
        $this->task(['error' => 'UPGRADE_FROZEN_MEMBER', 'message' => self::PLAIN, 'outcome' => 'failed', 'operator_only' => ['user_id' => 10, 'message' => self::NAMED]]);
        $r = $this->getJson('/api/v1/market/tasks/88', $this->gw(5, $user, $level))->assertOk()->assertJsonPath('data.result.message', $want)->assertJsonPath('data.result.outcome', 'failed');
        $this->assertArrayNotHasKey('operator_only', $r->json('data.result'));
        $user === 10 || $this->assertStringNotContainsString('员工72', json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        $this->getJson('/api/v1/market/tasks/88', $this->gw(6, $user, $level))->assertStatus(404);
    }

    public function test_other_results_are_not_touched(): void
    {
        $this->task($same = ['message' => '升好了', 'outcome' => 'succeeded', 'notices' => ['a']]);
        $this->assertSame($same, $this->getJson('/api/v1/market/tasks/88', $this->gw(5))->assertOk()->json('data.result'));
    }
}
