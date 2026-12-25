<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * 一次导出。目录由计费建好，里面的 job.json 写着哪家企业、哪次任务；命令行给的必须和它对得上，才肯取数。
 *
 *   job.json   任务
 *   stop       有这个文件 = 被取消了，尽快停
 *   work/      各步的结果：work/<步>/u-00001/（做完一份才改成这个名字，没改名的下次重做）
 *   parts/     封好的分卷
 */
final class Job
{
    private const TZ = 'Asia/Shanghai';

    private function __construct(
        public readonly string $dir,
        public readonly int $company,
        public readonly string $id,
        public readonly int $cutoff,
        private readonly int $until,
        public readonly int $batch,
        private readonly int $sleepMs,
    ) {}

    public static function open(string $dir, int $company, string $id, int $until = 0, int $batch = 200, int $sleepMs = 200): self
    {
        $real = realpath($dir);
        if ($real === false || $real !== rtrim($dir, '/') || is_link($dir)) {
            throw new RuntimeException('export: bad dir');
        }
        $j = Fs::json($real.'/job.json');
        if ($company <= 0 || $id === '' || ($j['company_id'] ?? null) !== $company || ($j['job'] ?? null) !== $id || ! is_int($j['cutoff'] ?? null)) {
            throw new RuntimeException('export: job mismatch');
        }

        return new self($real, $company, $id, $j['cutoff'], $until, max(1, min(1000, $batch)), max(0, min(5000, $sleepMs)));
    }

    /**
     * 同一次导出同时只能有一个取数程序在写。主程序被强行杀掉时，它叫起来的那个可能还在跑，新的要等它结束。
     *
     * @return resource 拿着它就是占着锁，程序结束自动放开
     */
    public function lock(int $wait = 120)
    {
        $h = Fs::open($this->dir.'/.lock', 'c');
        for ($end = time() + $wait; ! flock($h, LOCK_EX | LOCK_NB);) {
            $this->tick();
            if (time() >= $end) {
                throw new Stopped('busy');
            }
            usleep(200000);
        }

        return $h;
    }

    public function path(string $rel): string
    {
        return $this->dir.'/'.$rel;
    }

    /** 该停就停。长循环里每一批都要调 */
    public function tick(): void
    {
        clearstatcache(true, $this->dir.'/stop');
        if (is_file($this->dir.'/stop')) {
            throw new Stopped('cancelled');
        }
        if ($this->until > 0 && time() >= $this->until) {
            throw new Stopped('time');
        }
    }

    /** 批和批之间歇一下，不和线上抢 */
    public function pace(): void
    {
        $this->tick();
        if ($this->sleepMs > 0) {
            usleep($this->sleepMs * 1000);
        }
    }

    /**
     * 逐份做：清单第一次定下来就不再变，做完一份记一份，中断后从没做完的那一份重做。
     *
     * @param  callable(): list<array<string, mixed>>  $list
     * @param  callable(array<string, mixed>, Unit): void  $do
     */
    public function each(string $step, callable $list, callable $do): void
    {
        $base = $this->path('work/'.$step);
        Fs::mkdir($base);
        $units = Fs::json($base.'/units.json');
        if ($units === null) {
            $units = $list();
            Fs::putJson($base.'/units.json', $units);
        }
        $total = count($units);
        foreach (array_values($units) as $i => $u) {
            $dir = sprintf('%s/u-%05d', $base, $i + 1);
            if (! is_dir($dir)) {
                $this->tick();
                Fs::remove($dir.'.tmp');
                Fs::mkdir($dir.'.tmp');
                $out = new Unit($dir.'.tmp');
                $do($u, $out);
                $out->close();
                if (! rename($dir.'.tmp', $dir)) {
                    throw new RuntimeException('export: rename failed');
                }
            }
            Fs::putJson($base.'/progress.json', ['done' => $i + 1, 'total' => $total]);
        }
        Fs::putJson($base.'/done.json', ['units' => $total]);
    }

    /** 组织人员那一步留下的对照表（系统、表单的目录名，人名）：所有步骤用同一份，目录名才对得上 @return array<mixed> */
    public function shared(string $name): array
    {
        return Fs::json($this->path('work/org/u-00001/'.$name.'.json')) ?? throw new RuntimeException('export: no shared '.$name);
    }

    /** 截止时间，写成某个服务数据库里的样子 */
    public function cutoffAt(string $tz): string
    {
        return (new DateTimeImmutable('@'.$this->cutoff))->setTimezone(new DateTimeZone($tz))->format('Y-m-d H:i:s');
    }

    /** 库里的时间 → 北京时间文字；看不懂的原样给出来 */
    public static function time(mixed $v, string $tz = 'UTC'): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        try {
            $d = $v instanceof \DateTimeInterface ? DateTimeImmutable::createFromInterface($v) : new DateTimeImmutable((string) $v, new DateTimeZone($tz));

            return $d->setTimezone(new DateTimeZone(self::TZ))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return is_scalar($v) ? (string) $v : '';
        }
    }
}
