<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

use Illuminate\Console\Command;
use Throwable;

/**
 * 各服务的取数命令（契约 67 §18.3）。只读，用本服务自己的数据库账号，结果写进这次导出自己的目录。
 * 由计费的 release:export-run 调；没有「导出某企业全部数据」的网络接口。
 *
 * 退出码：0 做完；10 被取消或时间用完，下一轮接着做；其他 = 出错。
 */
abstract class ExportCommand extends Command
{
    public const STOPPED = 10;

    protected $signature = 'release:export-data {--company=} {--job=} {--dir=} {--step=} {--until=0} {--batch=200} {--sleep=200} {--base=*}';

    protected $description = '客户整包导出：取这个服务的数据（由计费调，不要手工跑）';

    /** @return array<string, callable(Job): void> */
    abstract protected function steps(): array;

    /** 这家在本服务大约有多少字节，只用来估空间 */
    abstract protected function estimate(Job $job): int;

    public function handle(): int
    {
        umask(0077);
        $step = (string) $this->option('step');
        try {
            $job = Job::open((string) $this->option('dir'), (int) $this->option('company'), (string) $this->option('job'), (int) $this->option('until'), (int) $this->option('batch'), (int) $this->option('sleep'));
            $lock = $job->lock();
            if ($step === 'estimate') {
                $this->line((string) $this->estimate($job));

                return self::SUCCESS;
            }
            $run = $this->steps()[$step] ?? null;
            if ($run === null) {
                $this->error('没有这一步');

                return self::INVALID;
            }
            $run($job);

            return self::SUCCESS;
        } catch (Stopped) {
            return self::STOPPED;
        } catch (Throwable $e) {
            report($e);
            // 只说类名：异常文字里可能有 SQL 和客户内容
            $this->error('EXPORT_STEP_FAILED '.class_basename($e).' '.basename($e->getFile()).':'.$e->getLine());

            return self::FAILURE;
        }
    }
}
