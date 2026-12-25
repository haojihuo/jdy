<?php

namespace App\Release;

use App\Infrastructure\Mongo\MongoBsonJson;
use Jdy2\Release\Export\Job;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use PDO;

/**
 * 子表的行。老企业的明细集合上没有按单据的索引，每一批都去查等于每批把整个集合扫一遍；
 * 所以没有索引时先扫一遍、存到这次导出自己的临时文件里，再按单据取。
 */
final class ExportLines
{
    private ?PDO $spool = null;

    /** @param list<string> $fieldIds 这张表单的子表字段 id 和 code */
    public function __construct(
        private readonly Manager $mongo,
        private readonly string $ns,
        private readonly array $fieldIds,
        private readonly Job $job,
        private readonly string $tmp,
    ) {
        if ($fieldIds !== [] && ! $this->indexed()) {
            $this->fill();
        }
    }

    /** @param list<string> $ids @return array<string, array<string, list<array<string, mixed>>>> 单据 => 子表 => 行 */
    public function of(array $ids): array
    {
        if ($this->fieldIds === [] || $ids === []) {
            return [];
        }
        $out = [];
        if ($this->spool !== null) {
            $q = $this->spool->prepare('select inst, field, vals from l where inst in ('.implode(',', array_fill(0, count($ids), '?')).') order by inst, line, n');
            $q->execute($ids);
            while ($r = $q->fetch(PDO::FETCH_NUM)) {
                $out[$r[0]][$r[1]][] = json_decode($r[2], true, 512, JSON_THROW_ON_ERROR);
            }

            return $out;
        }
        $cur = $this->mongo->executeQuery($this->ns, new Query(['instance_id' => ['$in' => array_map(static fn (string $i): ObjectId => new ObjectId($i), $ids)]], ['sort' => ['instance_id' => 1, 'subform_field_id' => 1, 'line_no' => 1]]));
        foreach ($cur as $r) {
            $r = MongoBsonJson::normalize((array) $r);
            $out[(string) $r['instance_id']][(string) ($r['subform_field_id'] ?? '')][] = (array) ($r['values'] ?? []);
        }

        return $out;
    }

    public function close(): void
    {
        $this->spool = null;
        @unlink($this->tmp);
    }

    private function indexed(): bool
    {
        [$db, $coll] = explode('.', $this->ns, 2);
        try {
            foreach ($this->mongo->executeCommand($db, new Command(['listIndexes' => $coll])) as $i) {
                if (array_key_first((array) $i->key) === 'instance_id') {
                    return true;
                }
            }
        } catch (\MongoDB\Driver\Exception\CommandException $e) {
            if ($e->getCode() !== 26) { // 26 = 还没有这个集合
                throw $e;
            }

            return true;
        }

        return false;
    }

    private function fill(): void
    {
        @unlink($this->tmp);
        $this->spool = new PDO('sqlite:'.$this->tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->spool->exec('pragma journal_mode=off; pragma synchronous=off; create table l (inst text, field text, line integer, n integer primary key, vals text)');
        $add = $this->spool->prepare('insert into l (inst, field, line, vals) values (?, ?, ?, ?)');
        $cur = $this->mongo->executeQuery($this->ns, new Query(['subform_field_id' => ['$in' => $this->fieldIds]], ['batchSize' => 1000, 'noCursorTimeout' => false]));
        $n = 0;
        $this->spool->beginTransaction();
        foreach ($cur as $r) {
            $r = MongoBsonJson::normalize((array) $r);
            $add->execute([(string) ($r['instance_id'] ?? ''), (string) $r['subform_field_id'], (int) ($r['line_no'] ?? 0), json_encode($r['values'] ?? [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
            if (++$n % 5000 === 0) {
                $this->job->pace();
            }
        }
        $this->spool->commit();
        $this->spool->exec('create index i on l (inst)');
    }
}
