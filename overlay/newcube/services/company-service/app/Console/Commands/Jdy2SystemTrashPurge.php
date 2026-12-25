<?php

namespace App\Console\Commands;

use App\Jdy2SystemTrash\Purge\Catalog;
use App\Jdy2SystemTrash\Purge\CompanyHold;
use App\Jdy2SystemTrash\Purge\Inspector;
use App\Jdy2SystemTrash\Purge\Purger;
use App\Jdy2SystemTrash\Purge\PurgeStop;
use App\Jdy2SystemTrash\Purge\Registry;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件：系统留底到期清理（契约 product/60 §6）。
 *
 * 不带 --run：只列清单，连接设成只读。带 --run：还要 jdy2_system_close.purge_enabled 打开、登记自检通过（Registry），缺一不可。
 */
class Jdy2SystemTrashPurge extends Command
{
    protected $signature = 'jdy2:system-trash-purge
        {--company= : 只看这家企业}
        {--trash= : 只看这一条留底（要同时给 --company）}
        {--run : 真的清；不带就只列清单}';

    protected $description = 'jdy2: 系统留底到期清理（默认只列清单，不删任何东西）';

    private bool $stop = false;

    public function handle(TenantConnectionManager $tenants, Inspector $look, Purger $purger, CompanyHold $hold, Registry $registry): int
    {
        $company = $this->number('company');
        $trash = $this->number('trash');
        if ($company === false || $trash === false || ($trash !== null && $company === null)) {
            $this->error('--company 和 --trash 要写正整数；写了 --trash 就要写 --company');

            return self::FAILURE;
        }
        $run = (bool) $this->option('run');
        if ($run && config('jdy2_system_close.purge_enabled') !== true) {
            $this->error('清理开关没有打开（JDY2_SYSTEM_TRASH_PURGE），什么都没做。');

            return self::FAILURE;
        }
        $unregistered = $registry->reason();
        if ($run && $unregistered !== null) {
            $this->error($unregistered.'。什么都没做。');

            return self::FAILURE;
        }
        if (! $run) {
            $this->info('只列清单，不删任何东西。');
            $unregistered !== null && $this->line('现在带 --run 也会被拒绝：'.$unregistered.'。');
            DB::unprepared('SET SESSION TRANSACTION READ ONLY');
        } elseif (! $purger->lock->take()) {
            $this->warn('另一台机器正在清，这次不做。');

            return self::SUCCESS;
        }
        if ($run) {
            $this->trap([SIGINT, SIGTERM], function (): void {
                $this->stop = true;
            });
        }

        $deadline = time() + 60 * max(1, (int) config('jdy2_system_trash_purge.max_minutes', 30));
        $seen = 0;
        $failed = false;
        try {
            if (($missing = array_values(array_diff($this->companies($tenants, $company, 'system_apps'), $this->companies($tenants, $company, Catalog::TRASH)))) !== []) {
                $this->line('还没建留底表、当作没有留底跳过的企业 '.count($missing).' 家：'.implode('、', $missing));
                Log::info('jdy2.system_trash_purge.no_table', ['company_ids' => $missing]);
            }
            foreach ($this->companies($tenants, $company, Catalog::TRASH) as $cid) {
                $tenants->configureMysql($cid);
                if ($look->columns(Catalog::TRASH) === []) {
                    continue;
                }
                if (! $run) {
                    $look->db()->unprepared('SET SESSION TRANSACTION READ ONLY');
                }
                $q = $look->db()->table(Catalog::TRASH)->whereIn('status', ['KEPT', 'PURGING']);
                $trash !== null ? $q->where('id', $trash) : $q->where('expires_at', '<=', now()->format('Y-m-d H:i:s'));
                foreach ($q->orderBy('id')->get() as $t) {
                    $seen++;
                    $this->newLine();
                    $this->line('企业 '.$cid.'「'.$this->companyName($cid).'」 系统 '.$t->system_id.'「'.$t->name.'」 留底 #'.$t->id.' 到期 '.$t->expires_at.' 状态 '.$t->status);
                    if (! $run) {
                        $this->show($look, $hold, $t, $cid);

                        continue;
                    }
                    if (! $this->clean($purger, $cid, (int) $t->id, $deadline)) {
                        $failed = true;
                    }
                    if ($this->stop || time() >= $deadline) {
                        break 2;
                    }
                }
            }
        } finally {
            $run && $purger->lock->release();
        }
        $this->newLine();
        $this->info($seen === 0 ? '没有要清的留底。' : '共 '.$seen.' 条。'.($run ? '' : '以上只是清单，没有删任何东西。'));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function show(Inspector $look, CompanyHold $hold, object $t, int $cid): void
    {
        if (($why = $hold->reason($cid) ?? $look->refusal($t) ?? $look->suspicion($t, $cid)) !== null) {
            $this->warn('  整条不会清：'.$why);

            return;
        }
        $id = (int) $t->system_id;
        $plan = $look->plan($t, $cid);
        $f = $plan['files'];
        $this->line('  【会清】清了就找不回来');
        foreach ($plan['rows'] as $table => $n) {
            $this->line('    '.Catalog::label($table, $id).'：'.$n.' 条');
        }
        $this->line('    附件：'.count($f['purge']).' 个，'.$this->mb($f['purge_bytes']).'（一共 '.$f['total'].' 个，'.$this->mb($f['bytes']).'）');
        $this->line('  【不会清】留下这些');
        $this->kept($f['keep'], $look->left($cid, $id));
        $this->line('    这条留底登记：只留系统号、系统名称、企业号、谁在什么时候关的、清了多少条；栏目、成员这些内容最后抹掉');
        $this->line('    企业的订单、授权、计费流水、发票、操作日志，还有单据转换、AI、数据流、官网的记录：都不动');
    }

    /** @param array<int, string> $files 附件号 => 原因 @param array<string, int> $left */
    private function kept(array $files, array $left): void
    {
        foreach (array_count_values($files) as $why => $n) {
            $this->line('    附件：'.$n.' 个，因为'.$why);
        }
        foreach ($left as $what => $n) {
            $this->line('    '.$what.'：'.$n.' 条');
        }
    }

    private function clean(Purger $purger, int $cid, int $trashId, int $deadline): bool
    {
        try {
            $r = $purger->purge($cid, $trashId, $deadline, fn (): bool => $this->stop, fn (string $step) => $this->line('  … '.$step));
            $s = $r['state'];
            $id = (int) $r['system_id'];
            $this->line('  【已清掉】');
            foreach ($s['done'] ?? [] as $table => $n) {
                $this->line('    '.Catalog::label($table, $id).'：'.$n.' 条');
            }
            $f = $s['files'] ?? [];
            $this->line('    附件：'.($f['deleted'] ?? 0).' 个，'.$this->mb((int) ($f['bytes'] ?? 0)));
            $this->line('  【留下了】');
            ($f['kept_count'] ?? 0) > 0 && $this->line('    附件一共 '.$f['kept_count'].' 个，原因最多列 200 个：');
            $this->kept($f['kept'] ?? [], $s['left'] ?? []);
            if (($f['content_left'] ?? []) !== []) {
                $this->warn('    附件登记删了、文件没删掉，要人工处理：'.implode('、', $f['content_left']));
            }
            $this->info('  清完了。');

            return true;
        } catch (PurgeStop $e) {
            $this->warn('  停下：'.$e->getMessage());
            Log::warning('jdy2.system_trash_purge.stopped', ['company_id' => $cid, 'trash_id' => $trashId, 'reason' => $e->getMessage()]);

            return $e->refused;
        } catch (Throwable $e) {
            // 不打印原文：数据库报错里会带连接信息和数据
            $this->error('  出错停下（'.class_basename($e).'），已经做完的有登记，下次接着清。');
            Log::error('jdy2.system_trash_purge.failed', ['company_id' => $cid, 'trash_id' => $trashId, 'error' => class_basename($e), 'at' => basename($e->getFile()).':'.$e->getLine()]);

            return false;
        }
    }

    /** @return list<int> 企业库里有这张表的企业 */
    private function companies(TenantConnectionManager $tenants, ?int $only, string $table): array
    {
        $out = [];
        foreach (DB::select('select TABLE_SCHEMA as d from information_schema.TABLES where TABLE_NAME = ?', [$table]) as $r) {
            if (preg_match('/(\d+)$/', (string) $r->d, $m) === 1 && $tenants->tenantMysqlDatabaseName((int) $m[1]) === $r->d && ($only === null || $only === (int) $m[1])) {
                $out[] = (int) $m[1];
            }
        }
        sort($out);

        return $out;
    }

    private function companyName(int $cid): string
    {
        return (string) (DB::table('companies')->where('id', $cid)->value('name') ?? '查不到');
    }

    private function number(string $name): int|false|null
    {
        $v = $this->option($name);

        return $v === null ? null : (preg_match('/^[1-9]\d{0,17}$/', (string) $v) === 1 ? (int) $v : false);
    }

    private function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, 2).' MB';
    }
}
