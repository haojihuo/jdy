<?php

namespace App\Jdy2History;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * jdy2 overlay 新增文件（第四波 Z3 数据修改留痕）：写一条修改历史。契约 product/26 §2。
 *
 * 两个入口：
 *   - record()：契约约定的对外签名，Z1 导入（import_create / import_update）直接调；
 *   - recordSnapshots()：本包的中间件用，带子表行（写前 / 写后各读一次的快照）。
 * 两者都「失败只记日志不抛」：历史写不进去，业务写入照样算成功。
 *
 * 企业：record() 的签名里没有企业号（契约 §2 定稿如此），从 $meta['company_id'] 取，没给就取当前请求头 X-Company-Id
 *（Z1 的导入接口经网关转发，同一进程里这个头一定在）。两个都没有就不记，记一条 warning。
 *
 * 「没有实际变化的不记」：update / system / approval / import_update / subform_* 在主表、子表、状态都没变时直接返回；
 * create / import_create / delete 总是记（记录的出生和消失本身就是要看的）。
 */
final class InstanceHistoryRecorder
{
    public const OPS = [
        'create', 'update', 'delete', 'subform_create', 'subform_update', 'subform_delete',
        'import_create', 'import_update', 'system', 'approval',
    ];

    public const SOURCES = ['web', 'import', 'api', 'docgen', 'approval', 'share']; // jdy2-g5: share source

    /** 没变化也要记的 */
    private const ALWAYS = ['create', 'import_create', 'delete'];

    public function __construct(
        private readonly HistoryStore $store,
        private readonly InstanceSnapshotReader $reader,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('jdy2_form_history.enabled', true);
    }

    /** before/after 为主表 code=>值；子表摘要放 $meta['subform_summary']；失败只记日志不抛 */
    public function record(int $systemId, int $columnId, string $instanceId, string $op,
                           ?array $before, ?array $after, array $fieldSchema, int $userId,
                           string $source, array $meta = []): void
    {
        try {
            if (! self::enabled()) {
                return;
            }
            $companyId = (int) ($meta['company_id'] ?? 0);
            if ($companyId <= 0) {
                $companyId = (int) (request()?->headers->get('X-Company-Id', 0) ?? 0);
            }
            if ($companyId <= 0) {
                Log::warning('jdy2.form_history.no_company', ['instance_id' => $instanceId, 'op' => $op]);

                return;
            }
            $differ = $this->differ($fieldSchema);
            $changes = $differ->rootChanges($before, $after);
            if (in_array($op, ['create', 'import_create'], true) && $before === null) {
                // 新增：记下创建时填了哪些字段（改前都是空）
                $changes = $differ->rootChanges(null, $after);
            } elseif ($op === 'delete') {
                $changes = [];
            }
            $subform = is_array($meta['subform_summary'] ?? null) ? array_values($meta['subform_summary']) : [];
            // 「按表单查最近修改」按记录创建人套数据范围，调用方没给就补上（新增 = 操作人；其余读一次主单）
            if (! isset($meta['instance_created_by'])) {
                $meta['instance_created_by'] = in_array($op, ['create', 'import_create'], true)
                    ? $userId
                    : $this->reader->createdBy($companyId, (int) (request()?->headers->get('X-System-Id', 0) ?? 0), $instanceId);
            }
            $this->write($companyId, $systemId, $columnId, $instanceId, $op, $changes, $subform, $userId, $source, $meta);
        } catch (\Throwable $e) {
            Log::error('jdy2.form_history.record_failed', [
                'instance_id' => $instanceId, 'op' => $op, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 中间件用：按写前 / 写后两份快照（InstanceSnapshotReader::read 的结果）算差异并写入。失败只记日志。
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array<string, mixed>  $meta
     */
    public function recordSnapshots(int $companyId, string $instanceId, string $op, ?array $before, ?array $after,
                                    array $fieldSchema, int $userId, string $source, array $meta = []): void
    {
        try {
            if (! self::enabled()) {
                return;
            }
            $ref = $after ?? $before;
            if ($ref === null) {
                return;
            }
            $differ = $this->differ($fieldSchema);
            $changes = $op === 'delete' ? [] : $differ->rootChanges($before['root_values'] ?? null, $after['root_values'] ?? null);

            $subform = [];
            if ($op !== 'delete') {
                if (($before === null || is_array($before['lines'] ?? null)) && is_array($after['lines'] ?? null)) {
                    $subform = $differ->subformChanges($before['lines'] ?? null, $after['lines']);
                } else {
                    $subform = $differ->subformCountChanges($before['line_counts'] ?? [], $after['line_counts'] ?? []);
                }
            }
            if ($before !== null && $after !== null && ($before['status'] ?? '') !== ($after['status'] ?? '')) {
                $meta['status_change'] = ['from' => (string) ($before['status'] ?? ''), 'to' => (string) ($after['status'] ?? '')];
            }
            $meta['definition_id'] ??= (int) ($ref['definition_id'] ?? 0);
            $meta['instance_created_by'] ??= (int) ($ref['created_by'] ?? 0);

            $this->write($companyId, (int) $ref['system_id'], (int) $ref['column_id'], $instanceId, $op, $changes, $subform, $userId, $source, $meta);
        } catch (\Throwable $e) {
            Log::error('jdy2.form_history.record_failed', [
                'company_id' => $companyId, 'instance_id' => $instanceId, 'op' => $op, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @param  list<array<string, mixed>>  $subform
     * @param  array<string, mixed>  $meta
     */
    private function write(int $companyId, int $systemId, int $columnId, string $instanceId, string $op,
                           array $changes, array $subform, int $userId, string $source, array $meta): void
    {
        $op = in_array($op, self::OPS, true) ? $op : 'update';
        $source = in_array($source, self::SOURCES, true) ? $source : 'api';
        $statusChange = is_array($meta['status_change'] ?? null) ? $meta['status_change'] : null;

        if (! in_array($op, self::ALWAYS, true) && $changes === [] && $subform === [] && $statusChange === null) {
            return;
        }

        $codes = array_values(array_unique(array_merge(
            array_map(static fn (array $c): string => (string) ($c['code'] ?? ''), $changes),
            array_map(static fn (array $s): string => (string) ($s['code'] ?? ''), $subform),
        )));

        $doc = [
            'system_id' => $systemId,
            'column_id' => $columnId,
            'instance_id' => strtolower($instanceId),
            'definition_id' => (int) ($meta['definition_id'] ?? 0),
            'op' => $op,
            'source' => $source,
            'actor_user_id' => max(0, $userId),
            'actor_name' => mb_substr((string) ($meta['actor_name'] ?? ($userId > 0 ? '' : '系统')), 0, 64),
            'request_id' => mb_substr((string) ($meta['request_id'] ?? self::requestId()), 0, 64),
            'changes' => $changes,
            'subform_summary' => $subform,
            'changed_codes' => array_values(array_filter($codes, static fn (string $c): bool => $c !== '')),
            'instance_created_by' => (int) ($meta['instance_created_by'] ?? 0),
        ];
        if ($statusChange !== null) {
            $doc['status_change'] = $statusChange;
        }
        if (isset($meta['job_id']) && (int) $meta['job_id'] > 0) {
            $doc['job_id'] = (int) $meta['job_id'];
        }
        if (isset($meta['note']) && is_string($meta['note']) && $meta['note'] !== '') {
            $doc['note'] = mb_substr($meta['note'], 0, 200);
        }
        $this->store->insert($companyId, $doc);
    }

    private function differ(array $fieldSchema): HistoryDiffer
    {
        return new HistoryDiffer(
            $fieldSchema,
            (int) config('jdy2_form_history.max_value_chars', 2000),
            (int) config('jdy2_form_history.max_cell_changes', 200),
        );
    }

    /** 同一个请求里的几条历史共用一个请求号（有 X-Request-Id 就用它） */
    public static function requestId(): string
    {
        $req = request();
        if ($req === null) {
            return (string) Str::uuid();
        }
        $id = $req->attributes->get('jdy2_history_request_id');
        if (! is_string($id) || $id === '') {
            $given = trim((string) $req->headers->get('X-Request-Id', ''));
            $id = preg_match('/^[A-Za-z0-9._:\-]{1,64}$/', $given) === 1 ? $given : (string) Str::uuid();
            $req->attributes->set('jdy2_history_request_id', $id);
        }

        return $id;
    }
}
