<?php

namespace App\Jdy2;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Domain\Workflow\Runtime\FlowTreeNavigator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * jdy2 overlay 新增文件（G7 2026-12-19）：FlowNotifier 一次补发里用到的查询缓存（实例、表单名、人名）。
 */
final class FlowNotifyContext
{
    /** @var array<int, object|null> */
    private array $instances = [];

    /** @var array<int, string> */
    private array $names = [];

    /** @var array<int, string> */
    private array $columns = [];

    private ?string $app = null;

    public function __construct(
        public readonly string $conn,
        public readonly int $companyId,
        public readonly int $systemId,
    ) {}

    public function instance(int $id): ?object
    {
        if (! array_key_exists($id, $this->instances)) {
            $this->instances[$id] = DB::connection($this->conn)->table(ApprovalRuntimeSchema::instancesTable($this->systemId))
                ->where('id', $id)->first(['id', 'column_id', 'initiator_id', 'status', 'result_comment', 'flow_snapshot']);
        }

        return $this->instances[$id];
    }

    /** @return array<string, mixed>|null */
    public function node(object $inst, string $nodeId): ?array
    {
        if ($nodeId === '') {
            return null;
        }
        $snap = json_decode((string) ($inst->flow_snapshot ?? ''), true);
        $nodes = is_array($snap['nodes'] ?? null) ? $snap['nodes'] : [];

        return FlowTreeNavigator::findNode($nodes, $nodeId);
    }

    public function formLabel(object $inst): string
    {
        $cid = (int) $inst->column_id;
        if (! array_key_exists($cid, $this->columns)) {
            $name = '';
            try {
                $name = (string) (DB::connection($this->conn)->table('system_columns')->where('id', $cid)->value('name') ?? '');
            } catch (Throwable) {
            }
            $this->columns[$cid] = trim($name) !== '' ? trim($name) : '单据';
        }

        return $this->columns[$cid];
    }

    public function appName(): string
    {
        if ($this->app === null) {
            try {
                $this->app = trim((string) (DB::connection($this->conn)->table('system_apps')->where('id', $this->systemId)->value('name') ?? ''));
            } catch (Throwable) {
                $this->app = '';
            }
        }

        return $this->app;
    }

    public function userName(int $userId): string
    {
        if ($userId <= 0) {
            return '有人';
        }
        if (! array_key_exists($userId, $this->names)) {
            $name = '';
            try {
                $name = (string) (DB::connection($this->conn)->table('iam_user')->where('user_id', $userId)->value('display_name') ?? '');
            } catch (Throwable) {
            }
            $this->names[$userId] = trim($name) !== '' ? trim($name) : '同事';
        }

        return $this->names[$userId];
    }

    /** 某人在这张单子上还没处理的待办号 */
    public function pendingTaskOf(int $instanceId, int $userId): ?int
    {
        $id = DB::connection($this->conn)->table(ApprovalRuntimeSchema::tasksTable($this->systemId))
            ->where('instance_id', $instanceId)->where('assignee_id', $userId)->where('status', 'pending')
            ->orderByDesc('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * 最近一条带意见的动作的意见（退回 / 驳回的理由）。
     *
     * @param  list<string>  $actions
     */
    public function lastComment(int $instanceId, array $actions): string
    {
        try {
            $row = DB::connection($this->conn)->table(ApprovalRuntimeSchema::actionsTable($this->systemId))
                ->where('instance_id', $instanceId)->whereIn('action', $actions)
                ->orderByDesc('id')->first(['task_id', 'payload']);
            if ($row === null) {
                return '';
            }
            $p = json_decode((string) ($row->payload ?? ''), true);
            $c = is_array($p) ? trim((string) ($p['comment'] ?? '')) : '';
            if ($c === '' && $row->task_id) {
                $c = trim((string) (DB::connection($this->conn)->table(ApprovalRuntimeSchema::tasksTable($this->systemId))
                    ->where('id', (int) $row->task_id)->value('comment') ?? ''));
            }

            return mb_substr($c, 0, 200);
        } catch (Throwable) {
            return '';
        }
    }
}
