<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

use RuntimeException;

/** 一份结果（一张表单、一份问卷……）：里面有几个要放进包的文件、引用了哪些附件、哪些没导出、各有多少条。 */
final class Unit
{
    /** @var list<array{path: string, src: string, bytes: int}> */
    private array $files = [];

    /** @var array<string, int> */
    private array $stats = [];

    /** @var array<string, resource> */
    private array $logs = [];

    public function __construct(private readonly string $dir) {}

    /** 登记一个要放进包的文件，返回写到哪里 */
    public function file(string $path): string
    {
        if (! Names::safe($path)) {
            throw new RuntimeException('export: bad path');
        }
        $src = sprintf('f%06d', count($this->files) + 1);
        $this->files[] = ['path' => $path, 'src' => $src, 'bytes' => 0];

        return $this->dir.'/'.$src;
    }

    /** 只给别的步骤用、不进包的对照表 */
    public function shared(string $name, mixed $data): void
    {
        Fs::putJson($this->sharedPath($name.'.json'), $data);
    }

    public function sharedPath(string $file): string
    {
        return $this->dir.'/'.$file;
    }

    /** 引用了文件服务里的一个附件；真有没有、是不是这家的，由文件服务那一步核对 */
    public function attach(string $path, string $by, int|string $id, string $name, string $from): void
    {
        if (! Names::safe($path)) {
            throw new RuntimeException('export: bad path');
        }
        Fs::line($this->log('refs'), ['path' => $path, 'by' => $by, 'id' => $id, 'name' => $name, 'from' => $from]);
        $this->add('refs', 1);
    }

    public function missing(string $path, string $name, string $from, string $why): void
    {
        Fs::line($this->log('missing'), ['path' => $path, 'name' => $name, 'from' => $from, 'why' => $why]);
        $this->add('missing', 1);
    }

    public function add(string $key, int $n): void
    {
        $this->stats[$key] = ($this->stats[$key] ?? 0) + $n;
    }

    /** 对数用：每张表各导出了多少条 */
    public function counted(string $kind, string $name, int $n): void
    {
        Fs::line($this->log('counts'), ['kind' => $kind, 'name' => $name, 'n' => $n]);
    }

    public function close(): void
    {
        foreach ($this->logs as $h) {
            Fs::close($h);
        }
        $this->logs = [];
        clearstatcache();
        foreach ($this->files as $i => $f) {
            $n = @filesize($this->dir.'/'.$f['src']);
            if ($n === false) {
                throw new RuntimeException('export: file not written');
            }
            $this->files[$i]['bytes'] = $n;
        }
        $h = Fs::open($this->dir.'/files.ndjson', 'wb');
        foreach ($this->files as $f) {
            Fs::line($h, $f);
        }
        Fs::close($h);
        Fs::putJson($this->dir.'/stats.json', $this->stats);
    }

    /** @return resource */
    private function log(string $name)
    {
        return $this->logs[$name] ??= Fs::open($this->dir.'/'.$name.'.ndjson', 'wb');
    }
}
