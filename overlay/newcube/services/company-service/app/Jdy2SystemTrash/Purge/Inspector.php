<?php

namespace App\Jdy2SystemTrash\Purge;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

/** 只看不改：能不能清、会清什么。调用前企业连接已经切好。 */
final class Inspector
{
    /** @var array<string, array<string, array<string, true>>> 库 => 表 => 列 */
    private array $schema = [];

    public function __construct(private readonly Docs $docs, private readonly Files $files, private readonly RefScan $refs) {}

    /** 在锁里重复做的那几条核对。能清返回 null，否则返回原因。 */
    public function refusal(object $t): ?string
    {
        $id = (int) $t->system_id;
        if (! in_array($t->status, ['KEPT', 'PURGING'], true)) {
            return $t->status === 'RECOVERED' ? '已经找回' : '状态是 '.$t->status;
        }
        if ($id <= 0 || $t->deleted_at === null || $t->expires_at === null) {
            return '留底登记不完整';
        }
        if ((string) $t->expires_at > now()->format('Y-m-d H:i:s')) {
            return '还没到期（'.$t->expires_at.'）';
        }
        if ($this->db()->table('system_apps')->where('id', $id)->exists()) {
            return '系统号 '.$id.' 现在有在用的系统';
        }
        $others = $this->db()->table(Catalog::TRASH)->where('system_id', $id)->where('id', '<>', $t->id)->where('status', '<>', 'PURGED')->get(['id', 'status', 'recovered_at']);
        foreach ($others as $o) {
            // 之前找回过、后来又删了一次的，旧登记不碍事
            if ($o->status !== 'RECOVERED' || $o->recovered_at === null || (string) $o->recovered_at > (string) $t->deleted_at) {
                return '同一个系统号还有另一条留底（#'.$o->id.'，'.$o->status.'），分不清数据是谁的';
            }
        }

        return null;
    }

    /** 数据本身对不对得上：有删除以后新建的、或专用表里混着别的系统号，就分不清是谁的 */
    public function suspicion(object $t, int $companyId): ?string
    {
        $id = (int) $t->system_id;
        $snap = json_decode((string) $t->snapshot, true);
        if ((int) ($snap['app']['id'] ?? 0) !== $id) {
            return '留底内容里的系统号对不上';
        }
        foreach (Catalog::tables($id) as ['table' => $table, 'column' => $column]) {
            $columns = $this->columns($table);
            if ($columns === [] || $table === 'jdy2_system_closures') {
                continue;
            }
            if ($column !== null && str_starts_with($table, Catalog::prefix($id)) && $this->db()->table($table)->where(static fn ($q) => $q->whereNull($column)->orWhere($column, '<>', $id))->exists()) {
                return $table.' 里混着别的系统的数据';
            }
            if (isset($columns['created_at']) && $this->mine($table, $column, $id)->where('created_at', '>', $t->deleted_at)->exists()) {
                return $table.' 里有删除之后新建的数据';
            }
        }
        $db = $this->database();
        $after = ['system_id' => $id, 'created_at' => ['$gt' => new UTCDateTime((strtotime($t->deleted_at.' UTC') + 1) * 1000)]];
        $main = array_merge(array_column(Catalog::records($id), 0), array_column(Catalog::collections($id), 'collection'));
        foreach ($main as $c) {
            if ($this->docs->count($db, $c, $after) > 0) {
                return $c.' 里有删除之后新建的数据';
            }
        }
        foreach (array_chunk($this->recordIds($id), 1000) as $chunk) {
            foreach (Catalog::records($id) as [$c]) {
                if ($this->docs->count($db, $c, ['_id' => ['$in' => $chunk], 'system_id' => ['$ne' => $id]]) > 0) {
                    return '索引里的单据在 '.$c.' 里属于别的系统';
                }
            }
        }
        if (($why = $this->historyTrouble($id, $after['created_at'])) !== null) {
            return $why;
        }
        foreach ($this->files->of($companyId, $id) as $f) {
            if ((string) $f['created_at'] > (string) $t->deleted_at) {
                return '有删除之后上传的附件（#'.$f['id'].'）';
            }
        }

        return null;
    }

    /**
     * 修改历史对不对得上单据。以前就被用户删掉的单据也会留下历史，那不算对不上，只是不清（见 left）。
     *
     * @param  array<string, mixed>  $after  晚于删除时间的条件
     */
    private function historyTrouble(int $systemId, array $after): ?string
    {
        $db = $this->database();
        if ($this->docs->count($db, Catalog::HISTORY, ['system_id' => $systemId, 'at' => $after]) > 0) {
            return '有删除之后新写的单据修改历史';
        }
        $mine = array_fill_keys($this->hex($this->recordIds($systemId)), true);
        foreach (array_chunk(array_keys($mine), 1000) as $chunk) {
            if ($this->historyElsewhere(array_map('strval', $chunk), $systemId)) {
                return '有的单据修改历史写着别的系统号，对不上归属';
            }
        }
        $gone = [];
        foreach ($this->docs->groups($db, Catalog::HISTORY, 'instance_id', ['system_id' => $systemId]) as [$hex]) {
            if (! is_string($hex) || preg_match('/^[0-9a-f]{24}$/', $hex) !== 1) {
                return '有的单据修改历史没写清是哪张单据，对不上归属';
            }
            isset($mine[$hex]) || $gone[] = $hex;
        }
        $mains = array_filter(array_keys($this->docs->collections($db)), static fn (string $c): bool => preg_match('/^(system_\d+_)?form_instances$/', $c) === 1);
        $indexes = array_filter($this->tableNames(), static fn (string $t): bool => preg_match('/^(system_\d+_)?form_instances_index$/', $t) === 1);
        foreach (array_chunk($gone, 1000) as $chunk) {
            $ids = array_map(static fn (string $h): ObjectId => new ObjectId($h), $chunk);
            foreach ($mains as $c) {
                if ($this->docs->count($db, $c, ['_id' => ['$in' => $ids]]) > 0) {
                    return '有的单据修改历史，对应的单据在别的系统里（'.$c.'）';
                }
            }
            foreach ($indexes as $table) {
                if ($this->db()->table($table)->whereIn('mongo_instance_id', $chunk)->exists()) {
                    return '有的单据修改历史，对应的单据在别的系统里（'.$table.'）';
                }
            }
        }

        return null;
    }

    /** 这些单据的修改历史里，有没有写着别的系统号的 @param list<string> $hex */
    public function historyElsewhere(array $hex, int $systemId): bool
    {
        return $this->docs->count($this->database(), Catalog::HISTORY, ['instance_id' => ['$in' => $hex], 'system_id' => ['$ne' => $systemId]]) > 0;
    }

    /** 这个系统的修改历史总共还有几条 */
    public function historyTotal(int $systemId): int
    {
        return $this->docs->count($this->database(), Catalog::HISTORY, ['system_id' => $systemId]);
    }

    /** 跟着现有单据走的修改历史 */
    private function historyOfRecords(int $systemId): int
    {
        $n = 0;
        foreach (array_chunk($this->hex($this->recordIds($systemId)), 1000) as $chunk) {
            $n += $this->docs->count($this->database(), Catalog::HISTORY, ['instance_id' => ['$in' => $chunk], 'system_id' => $systemId]);
        }

        return $n;
    }

    /** @param list<ObjectId> $ids @return list<string> */
    public function hex(array $ids): array
    {
        return array_map('strval', $ids);
    }

    /**
     * 会清什么。files.keep = 不清的附件和原因。
     *
     * @return array{rows: array<string, int>, files: array{total: int, bytes: int, purge: list<int>, purge_bytes: int, keep: array<int, string>}}
     */
    public function plan(object $t, int $companyId): array
    {
        $id = (int) $t->system_id;
        $rows = [];
        foreach (array_keys(Catalog::STEPS) as $step) {
            $rows += $this->rows($id, $step);
        }

        return ['rows' => array_filter($rows), 'files' => $this->filePlan($companyId, $id)];
    }

    /** @return array{total: int, bytes: int, purge: list<int>, purge_bytes: int, keep: array<int, string>} */
    public function filePlan(int $companyId, int $systemId): array
    {
        $all = $this->files->of($companyId, $systemId);
        $keep = $this->files->entangled($all);
        $rest = array_values(array_filter($all, static fn (array $f): bool => ! isset($keep[$f['id']])));
        $keep += $this->refs->run($companyId, $systemId, $rest, $rest === [] ? [] : array_fill_keys(array_map('strval', $this->recordIds($systemId)), true));
        $go = array_values(array_filter($all, static fn (array $f): bool => ! isset($keep[$f['id']])));
        ksort($keep);

        return ['total' => count($all), 'bytes' => array_sum(array_column($all, 'size')), 'purge' => array_column($go, 'id'), 'purge_bytes' => array_sum(array_column($go, 'size')), 'keep' => $keep];
    }

    /** 这一步还剩多少没清 @return array<string, int> */
    public function rows(int $systemId, string $step): array
    {
        $out = [];
        $db = $this->database();
        foreach ($step === 'records' ? Catalog::records($systemId) : [] as [$main, $lines]) {
            $out['mongo.'.$main] = $this->docs->count($db, $main, ['system_id' => $systemId]);
            $out['mongo.'.$lines] = 0;
            foreach (array_chunk($this->docs->has($db, $lines) ? $this->recordIds($systemId) : [], 1000) as $chunk) {
                $out['mongo.'.$lines] += $this->docs->count($db, $lines, ['instance_id' => ['$in' => $chunk]]);
            }
        }
        if ($step === 'records') {
            $out['mongo.'.Catalog::HISTORY] = $this->historyOfRecords($systemId);
        }
        foreach (Catalog::tables($systemId, $step) as ['table' => $table, 'column' => $column]) {
            $out[$table] = $this->columns($table) === [] ? 0 : $this->mine($table, $column, $systemId)->count();
        }
        foreach (Catalog::collections($systemId, $step) as ['collection' => $c]) {
            $out['mongo.'.$c] = $this->docs->count($db, $c, ['system_id' => $systemId]);
        }

        return $out;
    }

    /**
     * 这个系统全部单据的编号：主单集合里的，加上索引里有、主单已经不在的。
     *
     * @return list<ObjectId>
     */
    public function recordIds(int $systemId): array
    {
        $out = [];
        foreach (Catalog::records($systemId) as [$main]) {
            foreach ($this->docs->ids($this->database(), $main, ['system_id' => $systemId]) as $id) {
                $out[(string) $id] = $id;
            }
        }
        foreach (Catalog::tables($systemId, 'index') as ['table' => $table, 'column' => $column]) {
            foreach ($this->columns($table) === [] ? [] : $this->mine($table, $column, $systemId)->pluck('mongo_instance_id') as $hex) {
                preg_match('/^[0-9a-f]{24}$/', (string) $hex) === 1 && $out[(string) $hex] ??= new ObjectId((string) $hex);
            }
        }

        return array_values($out);
    }

    /** 数得出来、但不清的 @return array<string, int> 说明 => 数量 */
    public function left(int $companyId, int $systemId): array
    {
        $out = [];
        foreach (Catalog::left() as [$table, $column, $label]) {
            if (isset($this->columns($table)[$column])) {
                $out[$label.'（'.$table.'）'] = $this->db()->table($table)->where($column, (string) $systemId)->count();
            }
        }
        $db = $this->database();
        $out['以前就被删掉的单据留下的修改历史（mongo.'.Catalog::HISTORY.'）'] = $this->historyTotal($systemId) - $this->historyOfRecords($systemId);
        $own = Catalog::prefix($systemId).'print_templates';
        $out['没写系统号的打印模板（mongo.'.$own.'）'] = $this->docs->count($db, $own, ['system_id' => ['$ne' => $systemId]]);
        $out['本企业认不出系统的表单附件'] = $this->files->unlabelled($companyId);

        return array_filter($out);
    }

    /** @return array<string, true> 表不存在返回空 */
    public function columns(string $table): array
    {
        return $this->schema()[$table] ?? [];
    }

    /** @return list<string> */
    private function tableNames(): array
    {
        return array_map('strval', array_keys($this->schema()));
    }

    /** @return array<string, array<string, true>> 表 => 列 */
    private function schema(): array
    {
        $db = $this->database();
        if (! isset($this->schema[$db])) {
            $this->schema[$db] = [];
            foreach ($this->db()->select('select TABLE_NAME as t, COLUMN_NAME as c from information_schema.COLUMNS where TABLE_SCHEMA = ?', [$db]) as $r) {
                $this->schema[$db][$r->t][$r->c] = true;
            }
        }

        return $this->schema[$db];
    }

    public function mine(string $table, ?string $column, int $systemId): \Illuminate\Database\Query\Builder
    {
        $q = $this->db()->table($table);
        if ($column !== null) {
            return $q->where($column, $systemId);
        }
        if (! str_starts_with($table, Catalog::prefix($systemId))) {
            throw new PurgeStop($table.' 认不出归属');
        }

        return $q;
    }

    public function database(): string
    {
        return (string) $this->db()->getDatabaseName();
    }

    public function db(): ConnectionInterface
    {
        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
    }
}
