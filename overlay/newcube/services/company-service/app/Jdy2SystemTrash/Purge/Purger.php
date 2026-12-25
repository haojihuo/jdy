<?php

namespace App\Jdy2SystemTrash\Purge;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use MongoDB\BSON\ObjectId;

/**
 * 真清一条留底。每一小批都在企业库的一个事务里：先锁住留底这一行，重新核对，再删，再记进度。
 *
 * 「找回」「延长」也要先锁同一行，所以不会和某一批同时成功；开始清理（PURGING）以后就找不回来了。
 * 中途停在哪都行：没删的下次重新数、重新核对，接着删；删过的不会再删到别的东西。
 */
final class Purger
{
    private string $run = '';

    private int $deadline = 0;

    /** @param Closure(): bool $stopping 有人按了停止 */
    public function __construct(private readonly Inspector $look, private readonly Docs $docs, private readonly Files $files, public readonly PurgeLock $lock, private readonly CompanyHold $hold) {}

    /** @return array{system_id: int, status: string, state: array<string, mixed>} */
    public function purge(int $companyId, int $trashId, int $deadline, Closure $stopping, Closure $say): array
    {
        $this->run = (string) Str::uuid();
        $this->deadline = $deadline;
        $t = $this->look->db()->table(Catalog::TRASH)->where('id', $trashId)->first() ?? throw new PurgeStop('没有这条留底登记', true);
        $systemId = (int) $t->system_id;
        if (($why = $this->hold->reason($companyId) ?? $this->look->refusal($t) ?? $this->look->suspicion($t, $companyId)) !== null) {
            throw new PurgeStop($why, true);
        }
        $this->claim($trashId, $companyId, $systemId);
        $this->push($companyId, $trashId);
        Log::info('jdy2.system_trash_purge.start', ['company_id' => $companyId, 'system_id' => $systemId, 'trash_id' => $trashId]);

        foreach (Catalog::STEPS as $step => $label) {
            $say($label);
            if (($why = $this->hold->reason($companyId)) !== null) {
                throw new PurgeStop($why, true);
            }
            match ($step) {
                'files' => $this->filesStep($companyId, $systemId, $trashId, $stopping),
                'records' => $this->recordsStep($systemId, $trashId, $stopping),
                'close' => $this->closeStep($companyId, $systemId, $trashId),
                default => $this->rowsStep($step, $systemId, $trashId, $stopping),
            };
        }
        $this->push($companyId, $trashId);
        $row = $this->look->db()->table(Catalog::TRASH)->where('id', $trashId)->first();
        Log::info('jdy2.system_trash_purge.done', ['company_id' => $companyId, 'system_id' => $systemId, 'trash_id' => $trashId]);

        return ['system_id' => $systemId, 'status' => (string) $row->status, 'state' => (array) json_decode((string) $row->purge_state, true)];
    }

    /** 占住：KEPT → PURGING。之后每一批都要核对登记里还是不是这一次 */
    private function claim(int $trashId, int $companyId, int $systemId): void
    {
        // 开工前的总数只记一次。单据、附件不在企业库里，被强行中断时可能删了没记上，收尾用总数对齐
        $planned = ['rows' => [], 'files' => array_column($this->files->of($companyId, $systemId), 'size', 'id')];
        foreach (array_keys(Catalog::STEPS) as $step) {
            $planned['rows'] += array_filter($this->look->rows($systemId, $step));
        }
        // 收尾时剩下的历史不能比这个多
        $planned['history_left'] = $this->look->historyTotal($systemId) - ($planned['rows']['mongo.'.Catalog::HISTORY] ?? 0);
        $planned['files'] = ['count' => count($planned['files']), 'bytes' => array_sum($planned['files'])];
        $this->look->db()->transaction(function () use ($trashId, $planned): void {
            $t = $this->locked($trashId);
            if (($why = $this->look->refusal($t)) !== null) {
                throw new PurgeStop($why, true);
            }
            $s = (array) json_decode((string) $t->purge_state, true) + ['done' => [], 'files' => ['deleted' => 0, 'bytes' => 0, 'kept' => [], 'content_left' => []], 'planned' => $planned, 'started_at' => $this->now()];
            $s['run'] = $this->run;
            $this->save($trashId, $s, ['status' => 'PURGING']);
        });
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $work 收到进度，返回新的进度 */
    private function batch(int $trashId, Closure $work): void
    {
        $this->lock->assertHeld();
        $this->look->db()->transaction(function () use ($trashId, $work): void {
            $t = $this->locked($trashId);
            $s = (array) json_decode((string) $t->purge_state, true);
            if (($why = $this->look->refusal($t)) !== null) {
                throw new PurgeStop($why, true);
            }
            if ($t->status !== 'PURGING' || ($s['run'] ?? '') !== $this->run) {
                throw new PurgeStop('另一次清理接手了这条，本次停下', true);
            }
            $this->save($trashId, $work($s));
        });
    }

    private function filesStep(int $companyId, int $systemId, int $trashId, Closure $stopping): void
    {
        $plan = $this->look->filePlan($companyId, $systemId);
        $sizes = array_column($this->files->of($companyId, $systemId), 'size', 'id');
        $this->batch($trashId, static function (array $s) use ($plan): array {
            $s['step'] = 'files';
            $s['files']['kept_count'] = count($plan['keep']);
            $s['files']['kept'] = array_slice($plan['keep'], 0, 200, true);

            return $s;
        });
        foreach ($plan['purge'] as $id) {
            $this->pause($stopping);
            $this->batch($trashId, function (array $s) use ($id, $companyId, $systemId, $sizes): array {
                $ours = $this->files->stillOurs($id, $companyId, $systemId);
                if ($ours === false) {
                    throw new PurgeStop('附件 #'.$id.' 的归属变了', true);
                }
                if ($ours === true) {
                    // 附件服务说登记删了、内容没删掉的，记下编号，人工处理
                    if (! $this->files->purge($id, $companyId)) {
                        $s['files']['content_left'][] = $id;
                    }
                    $s['files']['deleted']++;
                    $s['files']['bytes'] += $sizes[$id] ?? 0;
                }

                return $s;
            });
        }
    }

    /** 先历史和明细，后主单：主单还在，剩下的就还认得出来 */
    private function recordsStep(int $systemId, int $trashId, Closure $stopping): void
    {
        $db = $this->look->database();
        foreach (Catalog::records($systemId) as [$main, $lines]) {
            do {
                $this->pause($stopping);
                $n = 0;
                $this->batch($trashId, function (array $s) use ($db, $main, $lines, $systemId, &$n): array {
                    $ids = $this->docs->ids($db, $main, ['system_id' => $systemId], $this->size());
                    $n = count($ids);
                    $s['step'] = 'records';

                    return $n === 0 ? $s : $this->dropRecords($s, $db, $main, $lines, $ids, $systemId);
                });
            } while ($n > 0);
        }
    }

    /** @param array<string, mixed> $s @param list<\MongoDB\BSON\ObjectId> $ids @return array<string, mixed> */
    private function dropRecords(array $s, string $db, string $main, string $lines, array $ids, int $systemId): array
    {
        $s = $this->dropHistory($s, $ids, $systemId);
        $s = $this->add($s, 'mongo.'.$lines, $this->docs->delete($db, $lines, ['instance_id' => ['$in' => $ids]]));

        return $this->add($s, 'mongo.'.$main, $this->docs->delete($db, $main, ['_id' => ['$in' => $ids], 'system_id' => $systemId]));
    }

    /** 这一批单据的修改历史。有一条写着别的系统号就停 @param array<string, mixed> $s @param list<ObjectId> $ids @return array<string, mixed> */
    private function dropHistory(array $s, array $ids, int $systemId): array
    {
        $hex = $this->look->hex($ids);
        if ($this->look->historyElsewhere($hex, $systemId)) {
            throw new PurgeStop('有的单据修改历史写着别的系统号，对不上归属', true);
        }

        return $this->add($s, 'mongo.'.Catalog::HISTORY, $this->docs->delete($this->look->database(), Catalog::HISTORY, ['instance_id' => ['$in' => $hex], 'system_id' => $systemId]));
    }

    private function rowsStep(string $step, int $systemId, int $trashId, Closure $stopping): void
    {
        foreach (Catalog::tables($systemId, $step) as ['table' => $table, 'column' => $column]) {
            if ($this->look->columns($table) === []) {
                continue;
            }
            do {
                $this->pause($stopping);
                $n = 0;
                $this->batch($trashId, function (array $s) use ($step, $table, $column, $systemId, &$n): array {
                    $s['step'] = $step;
                    if ($step === 'index') {
                        // 主单早就不在、只剩明细和历史的，靠索引里的编号清
                        $hex = $this->look->mine($table, $column, $systemId)->orderBy('id')->limit($this->size())->pluck('mongo_instance_id', 'id')->all();
                        $ids = array_map(static fn ($h) => new ObjectId($h), array_values(array_filter($hex, static fn ($h): bool => preg_match('/^[0-9a-f]{24}$/', (string) $h) === 1)));
                        $s = $ids === [] ? $s : $this->dropHistory($s, $ids, $systemId);
                        foreach ($ids === [] ? [] : Catalog::records($systemId) as [, $lines]) {
                            $s = $this->add($s, 'mongo.'.$lines, $this->docs->delete($this->look->database(), $lines, ['instance_id' => ['$in' => $ids]]));
                        }
                        $n = $hex === [] ? 0 : $this->look->mine($table, $column, $systemId)->whereIn('id', array_keys($hex))->delete();
                    } else {
                        $n = $this->look->mine($table, $column, $systemId)->limit($this->size())->delete();
                    }

                    return $this->add($s, $table, $n);
                });
            } while ($n > 0);
        }
        $db = $this->look->database();
        foreach (Catalog::collections($systemId, $step) as ['collection' => $c]) {
            do {
                $this->pause($stopping);
                $n = 0;
                $this->batch($trashId, function (array $s) use ($db, $c, $systemId, &$n): array {
                    $ids = $this->docs->ids($db, $c, ['system_id' => $systemId], $this->size());
                    $n = $ids === [] ? 0 : $this->docs->delete($db, $c, ['_id' => ['$in' => $ids], 'system_id' => $systemId]);

                    return $this->add($s, 'mongo.'.$c, $n);
                });
            } while ($n > 0);
        }
    }

    /** 从头再数一遍，一条都不剩（附件除外）才算清完。抹掉留底内容和标 PURGED 在同一个事务里：要么都成，要么下次重来 */
    private function closeStep(int $companyId, int $systemId, int $trashId): void
    {
        $this->batch($trashId, function (array $s) use ($companyId, $systemId, $trashId): array {
            foreach (array_keys(Catalog::STEPS) as $step) {
                if (($rest = array_filter($this->look->rows($systemId, $step))) !== []) {
                    throw new PurgeStop('收尾核对没通过，还剩：'.json_encode($rest, JSON_UNESCAPED_UNICODE));
                }
            }
            if ($this->look->historyTotal($systemId) > ($s['planned']['history_left'] ?? 0)) {
                throw new PurgeStop('收尾核对没通过，还有没清掉的单据修改历史');
            }
            $s['done'] = array_merge($s['done'], $s['planned']['rows']);
            $kept = array_column($this->files->of($companyId, $systemId), 'size', 'id');
            $s['files']['deleted'] = $s['planned']['files']['count'] - count($kept);
            $s['files']['bytes'] = $s['planned']['files']['bytes'] - array_sum($kept);
            $s['left'] = $this->look->left($companyId, $systemId);
            $s['step'] = 'done';
            $s['finished_at'] = $this->now();
            $this->look->db()->table(Catalog::TRASH)->where('id', $trashId)->update(['status' => 'PURGED', 'snapshot' => $this->receipt($companyId, $systemId, $trashId, $s)]);

            return $s;
        });
    }

    /** 清完以后留底内容只剩这些：栏目、成员、系统设置都抹掉 @param array<string, mixed> $s */
    private function receipt(int $companyId, int $systemId, int $trashId, array $s): string
    {
        $t = $this->locked($trashId);
        $app = (array) (json_decode((string) $t->snapshot, true)['app'] ?? []);
        $by = isset($app['closed_by']) ? (int) $app['closed_by'] : null;

        return json_encode([
            'v' => 1, 'purged' => true, 'company_id' => $companyId, 'system_id' => $systemId, 'name' => (string) $t->name,
            'closed_at' => $app['closed_at'] ?? null, 'closed_by' => $by,
            'closed_by_name' => $by === null ? null : $this->look->db()->table('iam_user')->where('company_id', $companyId)->where('user_id', $by)->value('display_name'),
            'purged_at' => $s['finished_at'], 'rows' => array_sum($s['done']), 'files' => $s['files']['deleted'], 'file_bytes' => $s['files']['bytes'],
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function pause(Closure $stopping): void
    {
        if ($stopping()) {
            throw new PurgeStop('收到停止信号，停在这里，下次接着清', true);
        }
        if (time() >= $this->deadline) {
            throw new PurgeStop('到了这次的时间上限，下次接着清', true);
        }
        usleep(max(0, (int) config('jdy2_system_trash_purge.sleep_ms', 200)) * 1000);
    }

    /** 平台留底目录跟着更新；那边没部署就跳过 */
    private function push(int $companyId, int $trashId): void
    {
        $index = 'App\\Domain\\SystemApps\\Jdy2Close\\TrashIndex';
        class_exists($index) && app($index)->push($companyId, $trashId);
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function add(array $s, string $what, int $n): array
    {
        $n > 0 && $s['done'][$what] = ($s['done'][$what] ?? 0) + $n;

        return $s;
    }

    private function locked(int $trashId): object
    {
        return $this->look->db()->table(Catalog::TRASH)->where('id', $trashId)->lockForUpdate()->first() ?? throw new PurgeStop('留底登记不见了', true);
    }

    /** @param array<string, mixed> $state @param array<string, mixed> $more */
    private function save(int $trashId, array $state, array $more = []): void
    {
        $this->look->db()->table(Catalog::TRASH)->where('id', $trashId)
            ->update($more + ['purge_state' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => $this->now()]);
    }

    private function size(): int
    {
        return max(1, (int) config('jdy2_system_trash_purge.batch', 200));
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }
}
