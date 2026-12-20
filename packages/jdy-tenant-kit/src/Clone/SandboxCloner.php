<?php

namespace Jdy2\TenantKit\Clone;

use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\DocumentStore;
use Jdy2\TenantKit\Store\TableNames;
use Jdy2\TenantKit\Support\Ids;

/**
 * ID 保真克隆（P5 §3.3）：把生产租户库里选定系统集合 S 的结构按**原 id** 复制进沙箱租户库。
 *
 * 为什么直接写库：沙箱库是新建的空库，按原 id 插入不会冲突；保留 id 后表单 JSON 里的 sourceSystemId / sourceColumnId、
 * 审批成员、发布范围成员全部原样有效，避开引用登记表覆盖不全的风险。生产库只读（源连接只做 SELECT / SHOW CREATE TABLE）。
 *
 * 懒建表与运行时 ALTER（R1）：沙箱里缺的表一律用**生产库的 SHOW CREATE TABLE** 建，结构与生产逐字一致
 * （包括上游运行时 ALTER 加出来的列），不依赖各服务的懒建逻辑；克隆后再由 TenantReader 两边导出比哈希兜底。
 *
 * 步骤：组织镜像（脱敏）→ 系统 / 栏目（含软删）/ 发布配置 / 访问成员 / 看板聚合定义 → 表单定义（MySQL 行 + Mongo 正文全部版本）
 *      → 审批流（只 active）→ 打印模板（未删的，MySQL + Mongo）→ 各表 AUTO_INCREMENT 抬到 10 亿。
 * 样例数据（P5 §3.3 第 9 步）一期不做：见交接单。
 */
final class SandboxCloner
{
    /** @var list<string> */
    private array $log = [];

    public function __construct(
        private readonly Db $src,
        private readonly Db $dst,
        private readonly DocumentStore $srcDocs,
        private readonly DocumentStore $dstDocs,
        private readonly int $sandboxCompanyId,
        private readonly TableNames $names = new TableNames(),
        private readonly ?\Closure $progress = null,
    ) {}

    /**
     * @param  list<int>  $systemIds  要克隆（可改）的系统
     * @param  list<int>  $referenceOnly  只读引用的外部系统（只克隆结构，不加锁，沙箱里禁止改）
     * @return array{tables: array<string, int>, documents: array<string, int>, log: list<string>}
     */
    public function clone(array $systemIds, array $referenceOnly = []): array
    {
        if ($this->src->driver() !== 'mysql' || $this->dst->driver() !== 'mysql') {
            throw new \LogicException('克隆只支持 MySQL（要用 SHOW CREATE TABLE 复制表结构）');
        }
        $apps = array_values(array_unique(array_map('intval', array_merge($systemIds, $referenceOnly))));
        $stats = ['tables' => [], 'documents' => []];

        $this->dst->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            $this->step('组织镜像（脱敏）');
            $stats['tables']['org_dept'] = $this->copyAll('org_dept', '1=1', [], ['company_id' => $this->sandboxCompanyId], true);
            $stats['tables']['iam_user'] = $this->copyAll('iam_user', 'deleted_at IS NULL', [], [
                'company_id' => $this->sandboxCompanyId,
                // 只留姓名、部门、级别：邮箱 / 工号 / 备注 / 头像清空（P5 §3.2）
                'email' => null, 'employee_no' => null, 'remark' => null, 'avatar_file_id' => null,
            ], true);
            $stats['tables']['org_user_dept'] = $this->copyAll('org_user_dept', '1=1', [], ['company_id' => $this->sandboxCompanyId], true);

            $in = Db::in($apps);
            $this->step('系统与栏目');
            $stats['tables']['system_apps'] = $this->copyAll('system_apps', 'id IN '.$in, []);
            $colTables = array_unique(array_map(fn (int $a) => $this->names->columns($a), $apps));
            foreach ($colTables as $t) {
                $stats['tables'][$t] = $this->copyAll($t, 'system_app_id IN '.$in, []);
            }
            foreach (['sys_app_access_member', 'form_publish', 'form_publish_scope', 'form_publish_scope_member'] as $t) {
                $stats['tables'][$t] = $this->copyAll($t, 'system_app_id IN '.$in, [], ['company_id' => $this->sandboxCompanyId]);
            }
            foreach (['dashboard_definitions', 'aggregate_definitions'] as $t) {
                $stats['tables'][$t] = $this->copyAll($t, 'system_app_id IN '.$in, []);
            }

            $this->step('表单定义');
            foreach ($apps as $a) {
                $t = $this->names->definitions($a);
                $rows = $this->src->hasTable($t) ? $this->src->select('SELECT * FROM '.$this->src->q($t).' WHERE system_id = ?', [$a]) : [];
                $stats['tables'][$t] = ($stats['tables'][$t] ?? 0) + $this->insertRows($t, $rows);
                $docs = $this->docs($this->names->schemaCollection($a), array_map(static fn ($r) => (string) $r['mongo_object_id'], $rows));
                $this->dstDocs->insertMany($this->names->schemaCollection($a), array_values($docs));
                $stats['documents'][$this->names->schemaCollection($a)] = ($stats['documents'][$this->names->schemaCollection($a)] ?? 0) + count($docs);
            }

            $this->step('审批流与打印模板');
            foreach ($apps as $a) {
                $ft = $this->names->approvalFlows($a);
                if ($this->src->hasTable($ft)) {
                    $stats['tables'][$ft] = $this->copyAll($ft, "status = 'active'", []);
                }
                $pt = $this->names->printTemplates($a);
                if ($this->src->hasTable($pt)) {
                    $rows = $this->src->select('SELECT * FROM '.$this->src->q($pt).' WHERE system_id = ? AND deleted_at IS NULL', [$a]);
                    $stats['tables'][$pt] = $this->insertRows($pt, $rows);
                    $docs = $this->docs($pt, array_map(static fn ($r) => (string) $r['mongo_object_id'], $rows));
                    $this->dstDocs->insertMany($pt, array_values($docs));
                    $stats['documents'][$pt] = count($docs);
                }
            }

            $this->step('自增起点抬到 10 亿');
            $raise = array_merge(['system_apps', 'form_publish', 'form_publish_scope', 'form_publish_scope_member', 'dashboard_definitions', 'aggregate_definitions', 'sys_app_access_member'], $colTables);
            foreach ($apps as $a) {
                $raise[] = $this->names->definitions($a);
                $raise[] = $this->names->approvalFlows($a);
                $raise[] = $this->names->printTemplates($a);
            }
            foreach (array_unique($raise) as $t) {
                if ($this->dst->hasTable($t)) {
                    $this->dst->exec('ALTER TABLE '.$this->dst->q($t).' AUTO_INCREMENT = '.Ids::NEW_OBJECT_FLOOR);
                }
            }
        } finally {
            $this->dst->exec('SET FOREIGN_KEY_CHECKS=1');
        }

        return $stats + ['log' => $this->log];
    }

    /** 沙箱里缺表就照生产建（去掉 AUTO_INCREMENT=n，免得把生产的水位带过来） */
    public function ensureTable(string $table): void
    {
        if ($this->dst->hasTable($table)) {
            return;
        }
        $row = $this->src->first('SHOW CREATE TABLE '.$this->src->q($table));
        $ddl = (string) ($row['Create Table'] ?? '');
        if ($ddl === '') {
            throw new \RuntimeException('生产库里没有表 '.$table);
        }
        $ddl = (string) preg_replace('/\sAUTO_INCREMENT=\d+/', '', $ddl);
        $this->dst->exec($ddl);
        $this->log[] = '按生产结构建表 '.$table;
    }

    /**
     * @param  array<string, mixed>  $override  列覆盖（沙箱企业 id、脱敏）
     * @param  bool  $replace  先清空沙箱表（组织表：开通时 company-service 种了默认部门 / 超管，要换成镜像）
     */
    private function copyAll(string $table, string $where, array $bind, array $override = [], bool $replace = false): int
    {
        if (! $this->src->hasTable($table)) {
            return 0;
        }
        $this->ensureTable($table);
        if ($replace) {
            $this->dst->exec('DELETE FROM '.$this->dst->q($table));
        }
        $rows = $this->src->select('SELECT * FROM '.$this->src->q($table).' WHERE '.$where, $bind);
        foreach ($rows as $i => $r) {
            foreach ($override as $k => $v) {
                if (array_key_exists($k, $r)) {
                    $rows[$i][$k] = $v;
                }
            }
        }

        return $this->insertRows($table, $rows);
    }

    /** @param list<array<string, mixed>> $rows */
    private function insertRows(string $table, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $this->ensureTable($table);
        // 重跑幂等：同 id 已在就跳过（克隆任务失败重试时不需要先清库）
        $cols = array_keys($rows[0]);
        $sql = 'INSERT IGNORE INTO '.$this->dst->q($table).' ('.implode(',', array_map([$this->dst, 'q'], $cols)).') VALUES ('.implode(',', array_fill(0, count($cols), '?')).')';
        $st = $this->dst->pdo->prepare($sql);
        $n = 0;
        foreach ($rows as $r) {
            $st->execute(array_values($r));
            $n += $st->rowCount();
        }

        return $n;
    }

    /** Mongo 源保留 BSON 类型；测试用的内存源直接读 */
    private function docs(string $collection, array $ids): array
    {
        return $this->srcDocs instanceof \Jdy2\TenantKit\Store\MongoDocumentStore
            ? $this->srcDocs->findRawByIds($collection, $ids)
            : $this->srcDocs->findByIds($collection, $ids);
    }

    private function step(string $msg): void
    {
        $this->log[] = $msg;
        if ($this->progress) {
            ($this->progress)($msg);
        }
    }
}
