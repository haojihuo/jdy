<?php

namespace Tests\Feature;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * jdy2 overlay（S06-5）：启用中的版本不能原地改坏；没有审批人、又没说可以跳过的节点不自动通过。
 * 标「旧代码会失败」的几条在没修之前会失败，即问题的证据。
 */
class Jdy2ActiveFlowSaveTest extends TestCase
{
    private const H = ['X-Company-Id' => '1', 'X-User-Id' => '5', 'X-Jdy2-Flow-Check' => '1'];

    private const C = TenantConnectionManager::MYSQL_CONNECTION;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        // withTenant 每次结束都会断开连接，内存库会丢，所以用文件库
        $this->file = (string) tempnam(sys_get_temp_dir(), 'xe');
        config(['tenant.enabled' => true, 'jdy2_audit.internal_token_enforce' => false,
            'database.connections.'.self::C => ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge(self::C);
        $this->mock(TenantConnectionManager::class, fn ($m) => $m->shouldReceive('configureMysql')->andReturnNull());
        Schema::connection(self::C)->create('system_apps', function (Blueprint $t): void {
            $t->id();
        });
        DB::connection(self::C)->table('system_apps')->insert(['id' => 1]);
    }

    protected function tearDown(): void
    {
        DB::purge(self::C);
        @unlink($this->file);
        parent::tearDown();
    }

    /** @param  array<string, mixed>|null  $advanced  null = 节点上没写过高级设置 */
    private static function node(array $members, ?array $advanced = null, string $id = 'a1'): array
    {
        $node = ['id' => $id, 'type' => 'approval', 'name' => '经理审批', 'approver' => ['mode' => 'member', 'strategy' => 'any',
            'members' => array_map(static fn (int $u): array => ['id' => $u, 'name' => 'u', 'user_id' => $u], $members)]];

        return $advanced === null ? $node : $node + ['advanced' => $advanced];
    }

    private function save(array $nodes, ?int $id = null, int $column = 7, array $headers = self::H): TestResponse
    {
        return $this->withHeaders($headers)->postJson('/api/v1/approval-flows', array_filter(['system_id' => 1, 'column_id' => $column, 'id' => $id, 'flow' => ['nodes' => $nodes]]));
    }

    private function enable(int $id): TestResponse
    {
        return $this->withHeaders(self::H)->postJson("/api/v1/approval-flows/{$id}/enable", ['system_id' => 1]);
    }

    private function active(array $nodes): int
    {
        $id = (int) $this->save($nodes)->assertSuccessful()->json('id');
        $this->enable($id)->assertOk();

        return $id;
    }

    /** 已经坏在库里的启用版本（修之前存进去的、或应用安装带来的） */
    private function brokenActive(array $nodes): void
    {
        $id = $this->active([self::node([9])]);
        DB::connection(self::C)->table('system_1_approval_flows')->where('id', $id)->update(['flow_json' => json_encode(['nodes' => $nodes])]);
    }

    private function start(string $form = 'form1'): TestResponse
    {
        return $this->withHeaders(self::H)->postJson('/api/v1/approval-runtime/start', ['system_id' => 1, 'column_id' => 7, 'form_instance_id' => $form, 'form_data' => ['f1' => 1]]);
    }

    private function rows(string $t): Collection
    {
        return DB::connection(self::C)->table('system_1_approval_'.$t)->orderBy('id')->get();
    }

    /** 旧代码会失败：存得进去，下一张单据没人批就通过 */
    public function test_empty_approver_cannot_be_saved_onto_the_active_version(): void
    {
        $id = $this->active([self::node([9])]);
        $before = $this->rows('flows')->first()->flow_json;
        $msg = (string) $this->save([self::node([], ['autoApprove' => [], 'emptyPolicy' => 'skip', 'emptyPolicyMembers' => []])], $id)->assertStatus(422)->json('message');
        foreach (['经理审批', '还没有选择审批成员', '新增版本'] as $word) {
            $this->assertStringContainsString($word, $msg);
        }
        $this->assertStringNotContainsString('无法启用', $msg);
        $this->assertSame($before, $this->rows('flows')->first()->flow_json);

        $this->start()->assertSuccessful();
        $this->assertSame(['running'], $this->rows('instances')->pluck('status')->all());
        $this->assertSame(9, (int) $this->rows('tasks')->first()->assignee_id);
    }

    /** 旧代码会失败 */
    public function test_unconfigured_node_is_refused_on_the_active_version(): void
    {
        $id = $this->active([self::node([9])]);
        $this->save([['id' => 'x', 'type' => 'approval', 'name' => '没配的']], $id)->assertStatus(422);
    }

    /** 旧代码会失败：条件分支的检查，人保存时拦，内部发布按 P4 的口径只记日志 */
    public function test_branch_gap_follows_the_same_stance_as_enabling(): void
    {
        $id = $this->active([self::node([9])]);
        $gap = [['id' => 'c', 'type' => 'condition', 'name' => '金额判断', 'branches' => [
            ['id' => 'b', 'name' => '小额', 'priority' => 1, 'isDefault' => false, 'condition' => ['logic' => 'all', 'rules' => [
                ['id' => 'r', 'fieldId' => 'f1', 'fieldLabel' => '金额', 'fieldType' => 'number', 'isSubfield' => false, 'operator' => 'lt', 'value' => '100', 'value2' => ''],
            ]], 'children' => [self::node([9])]],
        ]]];
        $this->save($gap, $id)->assertStatus(422);
        $this->save($gap, $id, 7, ['X-Jdy2-Flow-Check' => ''] + self::H)->assertSuccessful();
    }

    public function test_normal_editing_is_not_affected(): void
    {
        $id = $this->active([self::node([9])]);
        // 启用中的版本，内容合格照样能存
        $this->save([self::node([9]), self::node([8], null, 'a2')], $id)->assertSuccessful()->assertJsonPath('id', $id);
        // 设计器的正常做法：新增版本 → 半成品随便存 → 改好 → 启用
        $copy = (int) $this->withHeaders(self::H)->postJson('/api/v1/approval-flows/versions', ['system_id' => 1, 'column_id' => 7, 'copy_from_id' => $id])->assertCreated()->json('id');
        $this->save([self::node([])], $copy)->assertSuccessful();
        $this->save([self::node([])])->assertSuccessful()->assertJsonPath('id', $copy);
        $this->enable($copy)->assertStatus(422);
        $this->save([self::node([8])], $copy)->assertSuccessful();
        $this->enable($copy)->assertOk();
        // 降为历史的版本也照旧能存，启用时再查
        $this->save([self::node([])], $id)->assertSuccessful();
        $this->enable($id)->assertStatus(422);
        $this->assertSame('active', $this->rows('flows')->firstWhere('id', $copy)->status);
    }

    /** 旧代码会失败：拿自己管的栏目去改别的栏目的版本 */
    public function test_version_must_belong_to_the_column(): void
    {
        $id = $this->active([self::node([9])]);
        $this->save([self::node([5])], $id, 8)->assertStatus(422);
        $this->assertStringContainsString('"user_id":9', $this->rows('flows')->first()->flow_json);
    }

    /** 没写过「审批人为空时」的节点：这次不改，和以前一样跳过（要不要改成暂停另外定） */
    public function test_unset_empty_policy_is_unchanged(): void
    {
        $this->brokenActive([self::node([], null)]);
        $this->start('u')->assertSuccessful();
        $this->assertSame('approved', $this->rows('instances')->last()->status);
    }

    /** @return array<string, array{0: array<int|string, mixed>}> 运行时会整条跳过、没人批就通过的写法 */
    public static function skipped(): array
    {
        $branch = static fn (array $children): array => [['id' => 'c', 'type' => 'condition', 'name' => 'c', 'branches' => [['id' => 'b', 'isDefault' => true, 'children' => $children]]]];

        return ['整个清空' => [[]], '不是节点' => [['x' => 1]], '类型不认识' => [[['id' => 'z', 'type' => 'zzz']]], '没有类型' => [[['id' => 'z']]],
            '编号不从 0 开始' => [['5' => self::node([9])]], '分支里没有审批人' => [$branch([self::node([])])], '分支里类型不认识' => [$branch([['id' => 'z', 'type' => 'Approval']])]];
    }

    /** 旧代码会失败 */
    #[\PHPUnit\Framework\Attributes\DataProvider('skipped')]
    public function test_a_flow_nobody_approves_cannot_be_active(array $nodes): void
    {
        $body = static fn (int $id): array => ['system_id' => 1, 'column_id' => 7, 'id' => $id, 'flow' => ['nodes' => $nodes]];
        $id = $this->active([self::node([9])]);
        $this->withHeaders(self::H)->postJson('/api/v1/approval-flows', $body($id))->assertStatus(422);
        $this->assertStringContainsString('"user_id":9', $this->rows('flows')->first()->flow_json);
        // 先存成草稿再启用，也不行
        $draft = (int) $this->withHeaders(self::H)->postJson('/api/v1/approval-flows/versions', ['system_id' => 1, 'column_id' => 7])->json('id');
        $this->withHeaders(self::H)->postJson('/api/v1/approval-flows', $body($draft));
        $this->enable($draft)->assertStatus(422);
        $this->start()->assertSuccessful();
        $this->assertSame('running', $this->rows('instances')->last()->status);
    }

    /** 启用中的老流程里本来就有不认识的节点：再存时说清是哪个、怎么改；照着改了就能存 */
    public function test_message_names_the_unknown_node_and_how_to_fix_it(): void
    {
        $bad = ['id' => 'z', 'type' => 'zzz', 'name' => '财务复核'];
        $branch = ['id' => 'c', 'type' => 'condition', 'name' => 'c', 'branches' => [['id' => 'b', 'name' => '金额大于一万', 'isDefault' => true, 'children' => [self::node([9]), ['id' => 'y']]]]];
        $this->brokenActive([self::node([9]), $bad, $branch]);
        $id = (int) $this->rows('flows')->first()->id;
        $m = (string) $this->save([self::node([9]), $bad, $branch], $id)->assertStatus(422)->json('message');
        foreach (['主流程第 2 个节点「财务复核」系统不认识', '条件分支「金额大于一万」里第 2 个节点（没有名字）系统不认识', '重新打开流转设置', '加一个审批节点并选好审批人', '正在启用'] as $part) {
            $this->assertStringContainsString($part, $m);
        }
        // 页面打开时会去掉这种节点；补上审批节点后就能存
        $this->save([self::node([9]), self::node([8])], $id)->assertSuccessful();
        // 从老版本复制一份能存成草稿，启用时同样提示
        $this->brokenActive([self::node([9]), $bad]);
        $new = (int) $this->withHeaders(self::H)->postJson('/api/v1/approval-flows/versions', ['system_id' => 1, 'column_id' => 7, 'copy_from_id' => (int) $this->rows('flows')->last()->id])->assertCreated()->json('id');
        $this->assertStringContainsString('主流程第 2 个节点「财务复核」系统不认识', (string) $this->enable($new)->assertStatus(422)->json('message'));
    }

    /** 自动发布的做法：新建一版、写进去、启用，不受影响；旧版降为历史，内容不变 */
    public function test_automatic_publishing_still_works(): void
    {
        $h = ['X-Jdy2-Flow-Check' => ''] + self::H;
        $id = $this->active([self::node([9])]);
        $new = (int) $this->withHeaders($h)->postJson('/api/v1/approval-flows/versions', ['system_id' => 1, 'column_id' => 7])->assertCreated()->json('id');
        $this->save([self::node([8])], $new, 7, $h)->assertSuccessful();
        $this->withHeaders($h)->postJson("/api/v1/approval-flows/{$new}/enable", ['system_id' => 1])->assertOk();
        $this->withHeaders($h)->postJson("/api/v1/approval-flows/{$id}/enable", ['system_id' => 1])->assertOk(); // 回退：重新启用旧版
        $this->assertSame(['active', 'history'], [$this->rows('flows')->firstWhere('id', $id)->status, $this->rows('flows')->firstWhere('id', $new)->status]);
        $this->assertStringContainsString('"user_id":9', $this->rows('flows')->firstWhere('id', $id)->flow_json);
    }

    public function test_explicit_settings_still_apply(): void
    {
        $this->brokenActive([self::node([], ['emptyPolicy' => 'skip'])]);
        $this->start('s')->assertSuccessful();
        $this->assertSame('approved', $this->rows('instances')->last()->status);

        $this->brokenActive([self::node([], ['emptyPolicy' => 'pause'])]);
        $this->start('p')->assertSuccessful();
        $this->assertSame('paused', $this->rows('instances')->last()->status);

        $this->brokenActive([self::node([], ['emptyPolicy' => 'toMember', 'emptyPolicyMembers' => [['id' => 6, 'name' => 'u', 'user_id' => 6]]])]);
        $this->start('m')->assertSuccessful();
        $this->assertSame('running', $this->rows('instances')->last()->status);
        $this->assertSame(6, (int) $this->rows('tasks')->last()->assignee_id);
    }
}
