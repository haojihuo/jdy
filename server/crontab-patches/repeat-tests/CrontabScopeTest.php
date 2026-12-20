<?php
/**
 * jdy2（XL，RG-3）：消息中心「谁能管哪些任务」configs/jdy2_scope.php 的判定。不连库、不发请求。
 * 跑法：vendor/bin/phpunit server/crontab-patches/repeat-tests/CrontabScopeTest.php（任一带 phpunit 的 vendor 都行）。
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/files/configs/jdy2_scope.php';

class CrontabScopeTest extends TestCase
{
    private const TASKS = [
        1 => ['id' => 1, 'types' => 'auto', 'systemid' => ''],
        2 => ['id' => 2, 'types' => 'form', 'systemid' => '4'],
        3 => ['id' => 3, 'types' => 'form', 'systemid' => '3', 'projectid' => '30'],
        4 => ['id' => 4, 'types' => 'data', 'systemid' => ''],
        5 => ['id' => 5, 'types' => 'auto', 'systemid' => '3', 'filter_rules' => '{"systemId":4}'],
    ];

    private function scope(array $o = []): array
    {
        return $o + ['company_id' => 7, 'user_id' => 50, 'super' => false, 'push' => true, 'design' => [3], 'platform_read' => false, 'platform_write' => false];
    }

    private function allowed(string $action, array $res, array $scope): bool
    {
        $denied = jdy2_scope_decide($action, $res + ['cid' => 7], $scope, static function ($id) {
            return self::TASKS[(int)$id] ?? [];
        });
        return $denied === null;
    }

    public function test_task_systems(): void
    {
        $this->assertSame([], jdy2_scope_task_systems(self::TASKS[1]));
        $this->assertSame([0], jdy2_scope_task_systems(self::TASKS[4]), '表单类任务没写系统，分不清');
        $this->assertSame([3, 4], jdy2_scope_task_systems(self::TASKS[5]));
        $this->assertSame([3, 0], jdy2_scope_task_systems(['types' => 'form', 'systemId' => 3, 'filterRules' => ['definition_id' => 9]]));
        $this->assertSame([0], jdy2_scope_task_systems(['types' => '自定义时间', 'condition' => ['columnId' => 5]]));
        $this->assertSame([0], jdy2_scope_task_systems(['systemid' => 'abc']));
        $this->assertSame([0], jdy2_scope_task_systems(['systemid' => '-3']));
        $meta = static fn (array $m): string => 'S4 / 单::__meta=' . rawurlencode(json_encode($m));
        $this->assertSame([4], jdy2_scope_task_systems(['types' => 'data', 'sendtype' => $meta(['systemId' => 4, 'columnId' => 40])]), '老任务只在 sendtype 里写了系统');
        $this->assertSame([3, 4], jdy2_scope_task_systems(['types' => 'data', 'systemid' => '3', 'sendtype' => $meta(['systemId' => 4])]));
        $this->assertSame([], jdy2_scope_task_systems(['types' => 'auto', 'sendtype' => $meta(['systemId' => null, 'columnId' => null])]));
    }

    /** @return array<string, array{0: string}> */
    public static function taskActions(): array
    {
        $out = [];
        foreach (array_keys(jdy2_scope_task_actions()) as $a) {
            $out[$a] = [$a];
        }
        return $out;
    }

    #[DataProvider('taskActions')]
    public function test_actions_on_a_task(string $action): void
    {
        $admin = $this->scope();
        $this->assertTrue($this->allowed($action, ['id' => '1'], $admin));
        $this->assertTrue($this->allowed($action, ['id' => '3'], $admin));
        foreach (['2', '4', '5', '99', '0', 'x', ''] as $id) {
            $this->assertFalse($this->allowed($action, ['id' => $id], $admin), $action . ' ' . $id);
        }
        $this->assertFalse($this->allowed($action, [], $admin));
        $this->assertFalse($this->allowed($action, ['id' => '1'], $this->scope(['push' => false])), '员工、没有消息推送权限的管理员');
        foreach (['1', '2', '4', '5'] as $id) {
            $this->assertTrue($this->allowed($action, ['id' => $id], $this->scope(['super' => true])));
        }
        // 动别家企业的任务要平台权限，本企业的超管身份不算
        $this->assertFalse($this->allowed($action, ['id' => '1', 'cid' => 8], $this->scope(['super' => true])));
        $this->assertTrue($this->allowed($action, ['id' => '1', 'cid' => 8], $this->scope(['platform_read' => true, 'platform_write' => true])));
    }

    public function test_push_without_a_task_is_refused_even_for_super(): void
    {
        $this->assertFalse($this->allowed('pushmessage', ['tid' => '99'], $this->scope(['super' => true])));
        $this->assertFalse($this->allowed('pushmessage', ['tid' => '2', 'id' => '1'], $this->scope()), '和上游一样先认 tid');
    }

    public function test_create_and_preview_check_the_body(): void
    {
        foreach (['addcompanymessage', 'recipientpreview'] as $action) {
            $this->assertTrue($this->allowed($action, ['types' => 'auto'], $this->scope()));
            $this->assertTrue($this->allowed($action, ['types' => 'form', 'systemId' => '3'], $this->scope()));
            $this->assertFalse($this->allowed($action, ['types' => 'form', 'systemId' => '4'], $this->scope()));
            $this->assertFalse($this->allowed($action, ['types' => 'auto', 'systemId' => '3', 'filter_rules' => '{"system_id":"4"}'], $this->scope()));
            $this->assertFalse($this->allowed($action, ['types' => 'auto'], $this->scope(['push' => false])));
        }
        $this->assertFalse($this->allowed('recipientpreview', ['id' => '2'], $this->scope()));
    }

    public function test_platform_service_and_unknown_actions(): void
    {
        $super = $this->scope(['super' => true]);
        foreach (jdy2_scope_service_actions() as $a) {
            $this->assertFalse($this->allowed($a, [], $super), $a);
        }
        foreach (jdy2_scope_platform_write_actions() as $a) {
            $this->assertFalse($this->allowed($a, [], $this->scope(['super' => true, 'platform_read' => true])), $a);
            $this->assertTrue($this->allowed($a, [], $this->scope(['platform_write' => true])), $a);
        }
        foreach (jdy2_scope_platform_read_actions() as $a) {
            $this->assertFalse($this->allowed($a, [], $super), $a);
            $this->assertTrue($this->allowed($a, [], $this->scope(['platform_read' => true])), $a);
        }
        $this->assertFalse($this->allowed('pushmessage', ['cid' => 0, 'id' => '1'], $super));
        $this->assertFalse($this->allowed('somethingnew', [], $super));
        $this->assertFalse($this->allowed('companymessagesendrecordlist', ['adminid' => '51'], $this->scope()));
        $this->assertTrue($this->allowed('companymessagesendrecordlist', [], $this->scope(['push' => false])));
        $this->assertTrue($this->allowed('companymessagesendrecordlist', ['adminid' => '51'], $super));
    }

    public function test_every_action_of_the_controller_is_known(): void
    {
        $api = dirname(__DIR__, 3) . '/upstream/crontab/apps/unit/controllers/Api.php';
        if (!is_file($api)) {
            $this->markTestSkipped('没有上游代码');
        }
        preg_match_all('/public function act([A-Z]\w*)/', (string)file_get_contents($api), $m);
        $known = array_merge(jdy2_scope_personal_actions(), jdy2_scope_service_actions(), jdy2_scope_platform_write_actions(), jdy2_scope_platform_read_actions(),
            array_keys(jdy2_scope_task_actions()), ['companymessagelist', 'messagelist', 'messagedetail', 'uploadfile', 'companymessagesendrecordlist', 'addcompanymessage', 'recipientpreview']);
        $this->assertSame([], array_values(array_diff(array_map('strtolower', $m[1]), $known)));
    }

    public function test_scope_answer_must_be_complete(): void
    {
        $answer = [200, '{}'];
        $GLOBALS['jdy2_scope_transport'] = static function () use (&$answer) {
            return $answer;
        };
        try {
            $this->assertNull(jdy2_scope_fetch('Bearer x'), '没配网关地址就当没问到');
            $this->assertFalse(jdy2_scope_is_service(), '没配口令就谁都不认');
        } finally {
            unset($GLOBALS['jdy2_scope_transport']);
        }
    }
    /** XL 第 10 节：员工查自己的发送记录时，合并进来的任务只给显示要用的几项 */
    public function test_send_record_task_is_trimmed_for_employees(): void
    {
        $meta = 'S4 / 单::__meta=' . rawurlencode(json_encode(['systemId' => 4, 'columnId' => 40]));
        $task = ['id' => 9, 'title' => '周报提醒', 'types' => 'data', 'sendgrade' => '重要', 'content' => '请提交周报',
            'contenttype' => 'text', 'image' => 'a.png', 'imageposition' => 'top', 'confirm' => '需要确认', 'status' => '启用',
            'sendstyle' => '站内信', 'sendurl' => '/x', 'sendtime' => '2026-12-16 09:00',
            'sendman' => '张三,李四', 'sendmantype' => 'specifial', 'sendmanids' => '50,51,52,53', 'sendmanopenids' => 'oA,oB,oC',
            'sendmandeptid' => '8', 'systemid' => '4', 'projectid' => '40', 'condition' => '{"a":1}', 'filter_rules' => '{"systemId":4}',
            'datefield' => 'f1', 'readend' => '50,51', 'confirmendids' => '51', 'sendtype' => $meta, 'isdel' => '0'];
        $keep = ['id', 'title', 'types', 'sendgrade', 'content', 'contenttype', 'image', 'imageposition', 'confirm', 'status', 'sendstyle', 'sendurl', 'sendtime'];
        try {
            jdy2_scope_current($this->scope(['push' => false]) + ['cid' => 7]);
            $out = jdy2_scope_filter_sendrecord_task($task);
            $this->assertSame($keep, array_keys($out), '员工只拿显示要用的几项');
            $this->assertSame('请提交周报', $out['content']);

            jdy2_scope_current($this->scope(['push' => false]) + ['cid' => 0]);
            $this->assertSame($keep, array_keys(jdy2_scope_filter_sendrecord_task($task)), '不带 cid 也按本企业');

            jdy2_scope_current($this->scope(['push' => true, 'design' => [3]]) + ['cid' => 7]);
            $this->assertSame($keep, array_keys(jdy2_scope_filter_sendrecord_task($task)), '管理员，但任务的系统不在范围里');

            jdy2_scope_current($this->scope(['push' => true, 'design' => [4]]) + ['cid' => 7]);
            $this->assertSame($task, jdy2_scope_filter_sendrecord_task($task), '能管这个任务的管理员原样');

            jdy2_scope_current($this->scope(['super' => true, 'push' => false]) + ['cid' => 7]);
            $this->assertSame($task, jdy2_scope_filter_sendrecord_task($task), '企业超管原样');

            jdy2_scope_current($this->scope(['platform_read' => true, 'company_id' => 1]) + ['cid' => 7]);
            $this->assertSame($task, jdy2_scope_filter_sendrecord_task($task), '平台查看别家企业（判定已要求平台查看权限）');

            jdy2_scope_current(null);
            $this->assertSame($task, jdy2_scope_filter_sendrecord_task($task), '平台服务原样');

            jdy2_scope_current($this->scope(['push' => false]) + ['cid' => 7]);
            $this->assertSame([], jdy2_scope_filter_sendrecord_task([]));
            $this->assertSame([], jdy2_scope_filter_sendrecord_task(false));
        } finally {
            jdy2_scope_current(null);
        }
    }

    /** 收件箱任务清单里的 sendtype 去掉 ::__meta 尾巴（里面是系统号、栏目号） */
    public function test_inbox_fields_drop_sendtype_meta(): void
    {
        $meta = 'S4 / 单::__meta=' . rawurlencode(json_encode(['systemId' => 4]));
        $out = jdy2_scope_inbox_fields(['id' => 1, 'sendtype' => $meta, 'sendcompanyids' => '7,8'], 7);
        $this->assertSame('S4 / 单', $out['sendtype']);
        $this->assertSame('7', $out['sendcompanyids']);
    }
}
