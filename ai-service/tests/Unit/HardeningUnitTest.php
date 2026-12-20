<?php

namespace Tests\Unit;

use App\Jobs\Concerns\SessionMutex;
use App\Tools\Runtime\FileTextExtractor;
use App\Tools\Runtime\ToolException;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;
use ZipArchive;

/**
 * 审计 Z-189（压缩炸弹）、Z-120（会话级互斥）、Z-068（队列 retry_after / failOnTimeout）。
 */
class HardeningUnitTest extends TestCase
{
    private function zip(array $entries): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zt_');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bin = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bin;
    }

    public function test_xlsx_and_docx_that_inflate_beyond_the_cap_are_refused(): void
    {
        config(['tools.file.max_unzip_mb' => 1]);
        // 2MB 的重复字节压缩后只有几 KB：下载上限拦不住，解压上限要拦住
        $bomb = str_repeat('A', 2 * 1024 * 1024);
        $ext = app(FileTextExtractor::class);

        foreach ([
            ['bomb.xlsx', $this->zip(['xl/sharedStrings.xml' => $bomb, 'xl/worksheets/sheet1.xml' => '<x/>'])],
            ['bomb.docx', $this->zip(['word/document.xml' => $bomb])],
        ] as [$name, $bin]) {
            $this->assertLessThan(64 * 1024, strlen($bin));
            try {
                $ext->extract(['name' => $name, 'url' => 'data:application/octet-stream;base64,'.base64_encode($bin)]);
                $this->fail($name.' 应当被拒绝');
            } catch (ToolException $e) {
                $this->assertSame(400, $e->status);
                $this->assertStringContainsString('解压后超过', $e->getMessage());
            }
        }
    }

    public function test_zip_with_too_many_entries_is_refused(): void
    {
        config(['tools.file.max_zip_entries' => 10]);
        $entries = [];
        for ($i = 0; $i < 12; $i++) {
            $entries["xl/worksheets/sheet{$i}.xml"] = '<x/>';
        }

        $this->expectException(ToolException::class);
        app(FileTextExtractor::class)->extract(['name' => 'many.xlsx', 'url' => 'data:application/octet-stream;base64,'.base64_encode($this->zip($entries))]);
    }

    public function test_normal_xlsx_still_reads(): void
    {
        $bin = $this->zip([
            'xl/sharedStrings.xml' => '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>设备名称</t></si></sst>',
            'xl/worksheets/sheet1.xml' => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>',
        ]);
        $r = app(FileTextExtractor::class)->extract(['name' => 'ok.xlsx', 'url' => 'data:application/octet-stream;base64,'.base64_encode($bin)]);
        $this->assertStringContainsString('设备名称', $r['text']);
    }

    public function test_session_mutex_skips_a_second_job_but_allows_nesting_in_the_same_process(): void
    {
        config(['deepseek.session_lock_wait' => 0]);
        $job = new class
        {
            use SessionMutex;

            public int $timeout = 60;

            /** @var list<string> */
            public array $ran = [];

            public function go(int $session, string $tag, ?callable $inner = null): void
            {
                $this->withSessionLock($session, function () use ($tag, $inner): void {
                    $this->ran[] = $tag;
                    if ($inner !== null) {
                        $inner();
                    }
                });
            }

            public function drop(int $session): void
            {
                $this->releaseSessionLock($session);
            }
        };

        // 别的 worker 正拿着会话 5 的锁：本任务跳过，不执行
        $foreign = Cache::lock('ai_gen:job:5', 120);
        $this->assertTrue($foreign->get());
        $job->go(5, 'blocked');
        $this->assertSame([], $job->ran);

        // 别的会话不受影响；同一进程里嵌套（任务里派任务，sync 队列）直接放行
        $job->go(6, 'outer', fn () => $job->go(6, 'nested'));
        $this->assertSame(['outer', 'nested'], $job->ran);

        // 跑完锁已释放，下一次还能进
        $job->go(6, 'again');
        $this->assertSame(['outer', 'nested', 'again'], $job->ran);

        // failed() 里强制放锁之后，用户的重试不用等锁过期
        $job->drop(5);
        $job->go(5, 'after-release');
        $this->assertContains('after-release', $job->ran);
    }

    public function test_queue_retry_after_exceeds_every_job_timeout_and_jobs_fail_on_timeout(): void
    {
        $retryAfter = (int) config('queue.connections.database.retry_after');
        $jobs = glob(app_path('Jobs/*.php'));
        $this->assertNotEmpty($jobs);

        foreach ($jobs as $file) {
            $class = 'App\\Jobs\\'.basename($file, '.php');
            $defaults = (new \ReflectionClass($class))->getDefaultProperties();
            $this->assertArrayHasKey('timeout', $defaults, $class);
            $this->assertGreaterThan($defaults['timeout'], $retryAfter, $class.' 的超时不小于队列 retry_after，会被第二个 worker 重复领取');
            $this->assertTrue($defaults['failOnTimeout'] ?? false, $class.' 应当超时即失败');
            $this->assertSame(1, $defaults['tries'] ?? null, $class);
        }
    }
}
