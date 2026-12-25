<?php

namespace App\Billing\Release\Export;

use App\Billing\AlertService;
use App\Billing\Jdy2Notify;
use App\Billing\Release\Day;
use App\Billing\Release\ReleaseGates;
use App\Billing\Release\Switches;
use App\Billing\Upstream\UpstreamClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Jdy2\Release\Export\ExportCommand;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Stopped;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * 做整包导出的程序（只在 .9 上由定时任务调，低优先级）。全平台同时只做一家。
 * 每一步都能中断：杀掉、断电、重启、时间用完，下一轮从没做完的那一份接着做。
 */
class ExportRunner
{
    /** [步骤, 哪个服务, 占进度多少]，顺序不能换：后面的要用前面的结果 */
    private const STEPS = [
        ['org', 'newcube/services/forms-service', 2],
        ['forms', 'newcube/services/forms-service', 34],
        ['flows', 'newcube/services/workflow-service', 7],
        ['designs', 'newcube/services/workflow-service', 1],
        ['boards', 'newcube/services/forms-service', 1],
        ['qrcodes', 'newcube/services/forms-service', 1],
        ['qrimages', 'survey-service', 2],   // 照 qrcodes 留下的清单画，要排在它后面
        ['tables', 'newcube/services/datafactory-service', 4],
        ['survey', 'survey-service', 7],
        ['pages', 'page-service', 2],
        ['docs', 'weboffice-service', 4],
        ['maps', 'newcube/services/forms-service', 1],
        ['site', 'site-service', 3],
        ['aidocs', 'ai-service', 2],
        ['articles', 'newcube/services/company-service', 1],
        ['hardsys', 'ai-service', 4],
        ['resolve', self::OSS, 5],   // 核对前面登记的附件，要排在最后
    ];

    private const OSS = 'newcube/services/oss-service';

    /** 连续失败几次就停下通知平台 */
    private const MAX_TRIES = 5;

    private int $until = 0;

    private int $beat = 0;

    public function __construct(
        private readonly Exports $exports,
        private readonly ExportPacker $packer,
        private readonly AlertService $alerts,
        private readonly UpstreamClient $upstream,
        private readonly ReleaseGates $gates,
    ) {}

    /** @return string 这一轮做了什么，给日志用 */
    public function run(int $seconds): string
    {
        umask(0077);
        $root = Exports::root();
        if ($root === '') {
            return '没有配置导出目录';
        }
        $off = ! Switches::enabled() || ! $this->gates->exportOpen();
        if ($off && ! DB::table('rel_exports')->exists()) {
            return '开关关着';   // 从来没有导出过，没有要清理的，连锁文件也不建
        }
        if (! is_dir($root) || is_link($root) || ! is_writable($root)) {
            throw new RuntimeException('导出目录不存在或不能写');
        }
        $lock = Fs::open($root.'/.runner.lock', 'c');
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return '上一轮还在做';
        }
        try {
            $this->until = time() + $seconds;
            $this->cleanup();
            if ($off) {
                return '开关关着，只做到期清理';
            }
            $this->beat();
            $did = [];
            // 先接着做没做完的，再按先后；空间不够的跳过，不挡后面小的
            foreach (DB::table('rel_exports')->whereIn('status', Exports::LIVE)->orderByRaw("case when status = 'RUNNING' then 0 else 1 end")->orderBy('id')->pluck('id') as $id) {
                if (time() >= $this->until) {
                    break;
                }
                $did[] = $id.'='.$this->one((int) $id);
            }

            return $did === [] ? '没有要做的' : implode(' ', $did);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function one(int $id): string
    {
        $e = $this->exports->row($id);
        $dir = Exports::root().'/'.$e->dir;
        try {
            if (! in_array($e->status, Exports::LIVE, true)) {
                return $this->stopped($e);
            }
            if ($e->status === 'QUEUED' && ! $this->begin($e, $dir)) {
                return '空间不够，继续排队';
            }
            $job = Job::open($dir, (int) $e->company_id, (string) $id, $this->until);
            $before = 0;
            foreach (self::STEPS as [$step, $service, $weight]) {
                $this->mark($id, $step, $before);
                if (! is_file($dir.'/work/'.$step.'/done.json')) {
                    $this->child($job, $service, $step, [], function () use ($id, $dir, $step, $before, $weight): void {
                        $p = Fs::json($dir.'/work/'.$step.'/progress.json');
                        $this->mark($id, $step, $before + (int) floor($weight * (($p['total'] ?? 0) > 0 ? $p['done'] / $p['total'] : 0)));
                    });
                    if (! is_file($dir.'/work/'.$step.'/done.json')) {
                        throw new RuntimeException('export: step not finished');
                    }
                    $this->well($id);
                }
                $before += $weight;
            }
            $counts = $this->packer->pack($job, $e, $this->companyName((int) $e->company_id),
                fn (array $args) => $this->child($job, self::OSS, 'fetch', $args, static fn () => null),
                function (float $part) use ($id, $before): void {
                    $this->mustBeOn();
                    $this->mark($id, 'pack', $before + (int) floor((99 - $before) * $part));
                    $this->well($id);
                });

            return $this->ready($e, $counts, $dir);
        } catch (Stopped $s) {
            if ($s->getMessage() === 'space') {
                $this->noSpace($e);

                return '空间不够，先停下';
            }

            if ($this->exports->row($id)->status === 'CANCELLED') {
                return $this->stopped($e);
            }

            return $s->getMessage() === 'off' ? '开关关了，先停下，打开后接着做' : '这一轮时间用完，下一轮接着做';
        } catch (Throwable $x) {
            return $this->failed($e, $x);
        }
    }

    /** 估大小、看空间、建目录。false = 空间不够 */
    private function begin(object $e, string $dir): bool
    {
        $cid = (int) $e->company_id;
        Fs::remove($dir);
        Fs::mkdir($dir);
        $cutoff = time();
        Fs::putJson($dir.'/job.json', ['company_id' => $cid, 'job' => (string) $e->id, 'cutoff' => $cutoff, 'qr_base' => (string) config('release.export.qr_base')]);
        $job = Job::open($dir, $cid, (string) $e->id, $this->until);
        $need = 0;
        foreach (array_unique(array_column(self::STEPS, 1)) as $service) {
            $n = trim($this->child($job, $service, 'estimate', [], static fn () => null));
            if (! ctype_digit($n)) {
                throw new RuntimeException('export: bad estimate');
            }
            $need += (int) $n;
        }
        $free = $this->free();
        if ($free === null || $free < $need * 2 + (int) (config('release.export.min_free_gb') * 1024 ** 3)) {
            Fs::remove($dir);
            $this->noSpace($e);

            return false;
        }
        $ok = DB::table('rel_exports')->where('id', $e->id)->where('status', 'QUEUED')->update(['status' => 'RUNNING', 'error' => null, 'excludes' => json_encode(Excludes::now(), JSON_UNESCAPED_UNICODE), 'cutoff_at' => Day::at('@'.$cutoff)->setTimezone(config('app.timezone')), 'updated_at' => now()]);
        if ($ok === 0) {
            throw new Stopped('cancelled');
        }
        $this->exports->log($e, 'EXPORT_RUN', 'QUEUED', 'RUNNING');

        return true;
    }

    /** @param array<string, int> $counts */
    private function ready(object $e, array $counts, string $dir): string
    {
        $bytes = (int) DB::table('rel_export_parts')->where('export_id', $e->id)->sum('bytes');
        $until = now()->addDays((int) config('release.export.keep_days'));
        $ok = DB::table('rel_exports')->where('id', $e->id)->where('status', 'RUNNING')->update(['status' => 'READY', 'active_key' => null, 'progress' => 100, 'step' => '', 'error' => null, 'total_bytes' => $bytes,
            'counts' => json_encode($counts), 'finished_at' => now(), 'expires_at' => $until, 'updated_at' => now()]);
        if ($ok === 0) {
            throw new Stopped('cancelled');
        }
        $who = (string) (Fs::json($dir.'/work/org/u-00001/people.json')['user']['u'.$e->requested_by] ?? '');
        Fs::remove($dir.'/work');
        Fs::remove($dir.'/pack');
        $this->exports->log($e, 'EXPORT_READY', 'RUNNING', 'READY', ['bytes' => $bytes] + $counts);
        Jdy2Notify::send((int) $e->company_id, [], true, '整包导出做好了', ($who !== '' ? $who.' ' : '').'发起的整包导出已经做好，请在 '.Day::at($until)->format('Y-m-d H:i').' 之前到费用中心下载，过期会自动删除。如果不是你们自己操作的，请马上修改密码并联系客服。',
            '/plan-center', 'release-export:'.$e->id.':ready', '整包导出', 'important');

        return '做好了';
    }

    private function stopped(object $e): string
    {
        Fs::remove(Exports::root().'/'.$e->dir);

        return '已取消，文件已删';
    }

    private function failed(object $e, Throwable $x): string
    {
        // 只记类名和位置：异常文字里可能有客户内容
        Log::error('release.export.failed', ['export_id' => (int) $e->id, 'error' => class_basename($x), 'at' => basename($x->getFile()).':'.$x->getLine(), 'why' => str_starts_with($x->getMessage(), 'export: ') ? $x->getMessage() : null]);
        $tries = (int) $this->exports->row((int) $e->id)->tries + 1;
        if ($tries < self::MAX_TRIES) {
            DB::table('rel_exports')->where('id', $e->id)->whereIn('status', Exports::LIVE)->update(['tries' => $tries, 'error' => 'RETRY', 'updated_at' => now()]);

            return '出错，第 '.$tries.' 次，下一轮再试';
        }
        $ok = DB::table('rel_exports')->where('id', $e->id)->whereIn('status', Exports::LIVE)->update(['status' => 'FAILED', 'active_key' => null, 'tries' => $tries, 'error' => 'FAILED', 'finished_at' => now(), 'updated_at' => now()]);
        Fs::remove(Exports::root().'/'.$e->dir);
        DB::table('rel_export_parts')->where('export_id', $e->id)->delete();
        if ($ok > 0) {
            $this->exports->log($e, 'EXPORT_FAILED', $e->status, 'FAILED');
            $this->alerts->raise(null, 'CRITICAL', 'RELEASE_EXPORT_FAILED', '客户整包导出连续失败', '企业 '.$e->company_id.' 的整包导出（编号 '.$e->id.'）连续 '.$tries.' 次没做成，已停下，请查看日志。', [], 'release-export-failed:'.$e->id);
            Jdy2Notify::send((int) $e->company_id, [], true, '整包导出没有做成', '这次整包导出没有做成，不算次数，可以重新发起；一直不成请联系客服。', '/plan-center', 'release-export:'.$e->id.':failed', '整包导出', 'important');
        }

        return '连续失败，已停下';
    }

    private function noSpace(object $e): void
    {
        DB::table('rel_exports')->where('id', $e->id)->whereIn('status', Exports::LIVE)->update(['error' => 'SPACE', 'updated_at' => now()]);
        $this->alerts->raise(null, 'CRITICAL', 'RELEASE_EXPORT_SPACE', '导出目录空间不够', '企业 '.$e->company_id.' 的整包导出在排队，导出目录剩余空间不够，请清理或扩容，之后会自动开始。', [], 'release-export-space:'.now()->format('Ymd'));
    }

    /** 过期的删掉；取消、失败的剩文件也删掉；目录里没有记录对应的，放一天再删 */
    private function cleanup(): void
    {
        foreach (DB::table('rel_exports')->where('status', 'READY')->where('expires_at', '<=', now())->get() as $e) {
            if (DB::table('rel_exports')->where('id', $e->id)->where('status', 'READY')->update(['status' => 'EXPIRED', 'updated_at' => now()]) > 0) {
                $this->exports->log($e, 'EXPORT_EXPIRED', 'READY', 'EXPIRED');
            }
        }
        $keep = DB::table('rel_exports')->whereIn('status', [...Exports::LIVE, 'READY'])->pluck('id', 'dir');
        $known = DB::table('rel_exports')->pluck('id', 'dir');
        foreach (scandir(Exports::root()) ?: [] as $f) {
            $path = Exports::root().'/'.$f;
            if (preg_match('/^e\d+-[a-z0-9]{24}$/', $f) === 1 && ! isset($keep[$f]) && (isset($known[$f]) || filemtime($path) < time() - 86400)) {
                Fs::remove($path);
            }
        }
    }

    /**
     * 调一个服务的取数命令，返回它打印的内容。
     *
     * @param  list<string>  $args
     */
    private function child(Job $job, string $service, string $step, array $args, callable $poll): string
    {
        $cwd = rtrim((string) config('release.export.apps'), '/').'/'.$service;
        // 不能把计费自己的环境变量带过去：它们会盖住对方的配置，取错库
        $env = array_fill_keys(array_keys(getenv() + $_ENV + $_SERVER), false);
        foreach (['PATH', 'HOME', 'LANG', 'TMPDIR'] as $k) {
            if (getenv($k) !== false) {
                $env[$k] = getenv($k);
            }
        }
        $p = new Process([PHP_BINARY, '-d', 'memory_limit=1024M', 'artisan', 'release:export-data', '--company='.$job->company, '--job='.$job->id, '--dir='.$job->dir, '--step='.$step,
            '--until='.$this->until, '--batch='.config('release.export.batch'), '--sleep='.config('release.export.sleep_ms'), '--no-interaction', ...$args], $cwd, (array) config('release.export.child_env') + $env);
        $p->setTimeout(null);
        $p->start();
        try {
            for ($i = 0; $p->isRunning(); $i++) {
                usleep(200000);
                if ($i % 10 === 9) {
                    $this->beat();
                    $this->mustBeOn();
                    $poll();
                    if ($this->exports->row((int) $job->id)->status === 'CANCELLED') {
                        @touch($job->path('stop'));
                    }
                }
                if (time() > $this->until + 600) {
                    throw new RuntimeException('export: step hangs');
                }
            }
        } finally {
            $p->stop(10);
        }
        if ($p->getExitCode() === ExportCommand::STOPPED) {
            throw new Stopped(is_file($job->path('stop')) ? 'cancelled' : 'time');
        }
        if ($p->getExitCode() !== 0) {
            $say = preg_match('/EXPORT_STEP_FAILED [\w.: -]+/', $p->getOutput().$p->getErrorOutput(), $m) === 1 ? $m[0] : 'exit '.$p->getExitCode();
            Log::error('release.export.step_failed', ['export_id' => $job->id, 'step' => $step, 'say' => $say]);
            throw new RuntimeException('export: step '.$step.' failed');
        }

        return $p->getOutput();
    }

    private function mark(int $id, string $step, int $percent): void
    {
        DB::table('rel_exports')->where('id', $id)->update(['step' => strtoupper($step), 'progress' => min(99, max(0, $percent)), 'updated_at' => now()]);
    }

    /** 有进展就把连续失败次数清零 */
    private function well(int $id): void
    {
        DB::table('rel_exports')->where('id', $id)->where(static fn ($w) => $w->where('tries', '>', 0)->orWhereNotNull('error'))->update(['tries' => 0, 'error' => null]);
    }

    private function beat(): void
    {
        if (time() - $this->beat >= 30) {
            $this->beat = time();
            DB::table('rel_runtime')->where('id', 1)->update(['export_seen_at' => now()]);
        }
    }

    /** 做到一半开关被关掉：马上停，不算失败；状态和做好的部分都留着。这个程序启动时读的配置是旧的，所以去看最新的配置缓存 */
    private function mustBeOn(): void
    {
        $new = null;
        if (app()->configurationIsCached()) {
            try {
                $new = (require app()->getCachedConfigPath())['release'] ?? null;
            } catch (Throwable) {
                return;   // 正好在重写，下次再看
            }
        }
        $new ??= config('release');
        if (! ($new['enabled'] ?? false) || ($new['export']['dir'] ?? '') === '') {
            throw new Stopped('off');
        }
    }

    protected function free(): ?int
    {
        $n = @disk_free_space(Exports::root());

        return $n === false ? null : (int) $n;
    }

    private function companyName(int $cid): string
    {
        try {
            foreach ((array) ($this->upstream->resolveNames([$cid])['items'] ?? []) as $i) {
                if ((int) ($i['company_id'] ?? 0) === $cid) {
                    return (string) ($i['company_name'] ?? '');
                }
            }
        } catch (Throwable) {
        }

        return '';
    }
}
