<?php

namespace App\Domain\Workflow\Runtime;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 审批运行时表：按 system_id 分表，懒建表。
 */
final class ApprovalRuntimeSchema
{
    public static function tablePrefix(): string
    {
        return (string) config('tenant.app_table_prefix', 'system_');
    }

    public static function instancesTable(int $systemId): string
    {
        return self::tablePrefix().$systemId.'_approval_instances';
    }

    public static function tasksTable(int $systemId): string
    {
        return self::tablePrefix().$systemId.'_approval_tasks';
    }

    /**
     * 把 query 里的 system_id / system_ids 收成去重后的正整数列表。
     *
     * @param  list<int|string>|string|null  $systemIds
     * @return list<int>
     */
    public static function normalizeSystemIds(mixed $systemIds, int $singleId = 0): array
    {
        $ids = [];
        if ($singleId > 0) {
            $ids[] = $singleId;
        }
        $parts = [];
        if (is_string($systemIds) && $systemIds !== '') {
            $parts = explode(',', $systemIds);
        } elseif (is_array($systemIds)) {
            $parts = $systemIds;
        }
        foreach ($parts as $part) {
            $n = (int) $part;
            if ($n > 0) {
                $ids[] = $n;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    public static function nodeRunsTable(int $systemId): string
    {
        return self::tablePrefix().$systemId.'_approval_node_runs';
    }

    public static function actionsTable(int $systemId): string
    {
        return self::tablePrefix().$systemId.'_approval_actions';
    }

    public static function ensureAll(string $conn, int $systemId): void
    {
        self::ensureInstances($conn, $systemId);
        self::ensureTasks($conn, $systemId);
        self::ensureNodeRuns($conn, $systemId);
        self::ensureActions($conn, $systemId);
    }

    private static function ensureInstances(string $conn, int $systemId): void
    {
        $table = self::instancesTable($systemId);
        if (Schema::connection($conn)->hasTable($table)) {
            self::ensureInstanceColumns($conn, $table);
            self::ensureInstanceIndexes($conn, $table, $systemId);

            return;
        }

        $s = (string) $systemId;
        $initiatorIndex = self::initiatorIndexName($systemId);
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s, $initiatorIndex): void {
            $t->id();
            $t->unsignedInteger('system_id');
            $t->unsignedInteger('column_id');
            $t->string('form_instance_id', 64);
            $t->unsignedBigInteger('form_definition_id')->nullable();
            $t->unsignedBigInteger('flow_version_id')->nullable();
            $t->json('flow_snapshot');
            $t->json('form_data')->nullable();
            $t->json('field_map')->nullable();
            // revoked 是发起人主动撤回；cancelled 留给管理员强制终止，两者别混
            $t->string('status', 32)->default('running'); // running|approved|rejected|revoked|cancelled|paused|returned
            $t->string('current_node_id', 64)->nullable();
            $t->json('current_path')->nullable();
            $t->string('resume_mode', 16)->nullable(); // restart|current
            $t->string('resume_node_id', 64)->nullable();
            $t->unsignedBigInteger('initiator_id');
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('result_comment', 500)->nullable();
            $t->timestamps();
            $t->index(['form_instance_id', 'status'], 'idx_ai_form_st_'.$s);
            $t->index(['status', 'updated_at'], 'idx_ai_st_upd_'.$s);
            $t->index(['initiator_id', 'id'], $initiatorIndex);
        });
    }

    /**
     * 「我发起的」的索引：按 initiator_id 定位，再顺着 id 倒序取最近的一页。
     *
     * 带上 id 是因为列表固定 orderByDesc('id')，只索引 initiator_id 的话
     * 拿到行还要再排一次。status 不进索引——列表默认查全部状态，把 status
     * 夹在中间反而让 id 用不上，而按状态筛的调用本来就只落在自己发起的那些行上。
     */
    private static function initiatorIndexName(int $systemId): string
    {
        return 'idx_ai_init_id_'.$systemId;
    }

    /**
     * 已建表的租户补齐后加的索引。
     *
     * 缺这条索引时「我发起的」只能倒扫主键逐行筛 initiator_id，
     * 在某个系统里没发起过流程的人要扫完整张表才知道结果为空。
     */
    private static function ensureInstanceIndexes(string $conn, string $table, int $systemId): void
    {
        $name = self::initiatorIndexName($systemId);
        if (Schema::connection($conn)->hasIndex($table, $name)) {
            return;
        }

        Schema::connection($conn)->table($table, function (Blueprint $t) use ($name): void {
            $t->index(['initiator_id', 'id'], $name);
        });
    }

    /**
     * 已建表的租户补齐后加的列。
     *
     * field_map：字段 id → 存储 code / 所属子表，取自提交时的表单结构。
     * form_data 以 code 为键，而审批侧配的是字段 id，定位字段值时要靠它对上。
     *
     * form_definition_id：提交时的表单结构版本。表单结构走版本链而不是按实例做全量快照，
     * 记住版本号，历史单据才能用当时那版结构渲染，而不是永远拿栏目最新的一版。
     *
     * resume_mode / resume_node_id：退回给发起人时定下的「重新提交后怎么走」。
     * 退回那一刻就要把走向固定下来——节点上配的可能是「由退回操作人选择」，
     * 选择结果只存在于那一次操作里，不落库的话发起人重新提交时就无从得知了。
     */
    private static function ensureInstanceColumns(string $conn, string $table): void
    {
        $addFieldMap = ! Schema::connection($conn)->hasColumn($table, 'field_map');
        $addDefinition = ! Schema::connection($conn)->hasColumn($table, 'form_definition_id');
        $addResume = ! Schema::connection($conn)->hasColumn($table, 'resume_mode');
        if (! $addFieldMap && ! $addDefinition && ! $addResume) {
            return;
        }

        Schema::connection($conn)->table($table, function (Blueprint $t) use ($addFieldMap, $addDefinition, $addResume): void {
            if ($addFieldMap) {
                $t->json('field_map')->nullable()->after('form_data');
            }
            if ($addDefinition) {
                $t->unsignedBigInteger('form_definition_id')->nullable()->after('form_instance_id');
            }
            if ($addResume) {
                $t->string('resume_mode', 16)->nullable()->after('current_path');
                $t->string('resume_node_id', 64)->nullable()->after('resume_mode');
            }
        });
    }

    private static function ensureTasks(string $conn, int $systemId): void
    {
        $table = self::tasksTable($systemId);
        if (Schema::connection($conn)->hasTable($table)) {
            self::ensureTaskColumns($conn, $table);

            return;
        }

        $s = (string) $systemId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedBigInteger('instance_id');
            $t->string('node_id', 64);
            $t->string('node_name', 128)->nullable();
            $t->unsignedBigInteger('assignee_id');
            $t->string('task_type', 32)->default('approve'); // approve|cc
            // queued 是后加签任务的等待态：加签人已定，但要等发起加签的人处理完才轮到他
            $t->string('status', 32)->default('pending'); // pending|queued|done|cancelled|skipped
            $t->string('action', 32)->nullable(); // approve|reject
            $t->string('comment', 1000)->nullable();
            // 手写签名图片在 oss-service 的文件 id；节点没开签名或没签时为空
            $t->unsignedBigInteger('signature_file_id')->nullable();
            $t->unsignedInteger('seq')->default(1);
            $t->unsignedBigInteger('parent_task_id')->nullable();
            $t->string('sign_mode', 16)->nullable(); // before|after|parallel
            // 这条待办为什么会落到他手上；常规轮到他审时为空
            $t->string('source', 16)->nullable(); // rollback|transfer
            // 抄送知会的阅读时刻，空即未读。审批任务用不上：他点没点过看 status 就知道
            $t->timestamp('read_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->index(['assignee_id', 'status'], 'idx_at_assignee_st_'.$s);
            $t->index(['instance_id', 'node_id', 'status'], 'idx_at_inst_node_st_'.$s);
        });
    }

    /**
     * 已建表的租户补齐后加的列。
     *
     * 加签任务仍然是 approve 类型的任务——加签人完整继承节点的字段权限、要进待办、
     * 要参与汇聚计数，把它另立门类等于让每处查询都记得多带一种类型。
     * 这几列只回答「它是不是加签来的、相对谁、在前还是在后」。
     *
     * parent_task_id：发起加签的那条任务。前加签靠它冻结宿主，后加签靠它决定何时激活。
     * sign_mode：before / after 用于或签与依次（方向有意义），parallel 用于会签的「新增负责人」。
     * source：这条待办为什么落到他手上——退回打回来的、别人转交来的，常规轮到他审时为空。
     * read_at：抄送知会看过没有。抄送任务落库即 done，status 那一栏已经被「不参与审批
     * 汇聚」这件事占掉了，兼职不了「看没看过」，只能另开一列。
     *
     * 每一批列各判各的，不能只看最后一批：加签那两列先上线，source、read_at 陆续后加，
     * 只判最后一列会让已经补过前几批的租户再 ALTER 一次。
     */
    private static function ensureTaskColumns(string $conn, string $table): void
    {
        if (! Schema::connection($conn)->hasColumn($table, 'sign_mode')) {
            Schema::connection($conn)->table($table, function (Blueprint $t): void {
                $t->unsignedBigInteger('parent_task_id')->nullable()->after('seq');
                $t->string('sign_mode', 16)->nullable()->after('parent_task_id');
            });
        }

        if (! Schema::connection($conn)->hasColumn($table, 'source')) {
            Schema::connection($conn)->table($table, function (Blueprint $t): void {
                $t->string('source', 16)->nullable()->after('sign_mode');
            });
        }

        if (! Schema::connection($conn)->hasColumn($table, 'read_at')) {
            Schema::connection($conn)->table($table, function (Blueprint $t): void {
                $t->timestamp('read_at')->nullable()->after('source');
            });
        }

        if (! Schema::connection($conn)->hasColumn($table, 'signature_file_id')) {
            Schema::connection($conn)->table($table, function (Blueprint $t): void {
                $t->unsignedBigInteger('signature_file_id')->nullable()->after('comment');
            });
        }
    }

    private static function ensureNodeRuns(string $conn, int $systemId): void
    {
        $table = self::nodeRunsTable($systemId);
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $s = (string) $systemId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedBigInteger('instance_id');
            $t->string('node_id', 64);
            $t->string('node_type', 32);
            $t->string('node_name', 128)->nullable();
            $t->string('parent_node_id', 64)->nullable();
            $t->string('branch_id', 64)->nullable();
            $t->json('path')->nullable();
            $t->string('status', 32)->default('pending');
            $t->json('assignee_ids')->nullable();
            $t->string('strategy', 16)->nullable();
            $t->string('matched_branch_id', 64)->nullable();
            $t->json('match_detail')->nullable();
            $t->string('result_action', 32)->nullable();
            $t->json('result_payload')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->unique(['instance_id', 'node_id'], 'uk_anr_inst_node_'.$s);
        });
    }

    private static function ensureActions(string $conn, int $systemId): void
    {
        $table = self::actionsTable($systemId);
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $s = (string) $systemId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedBigInteger('instance_id');
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('actor_id');
            $t->string('action', 32);
            $t->string('from_node_id', 64)->nullable();
            $t->string('to_node_id', 64)->nullable();
            $t->json('payload')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['instance_id', 'created_at'], 'idx_aa_inst_at_'.$s);
        });
    }
}
