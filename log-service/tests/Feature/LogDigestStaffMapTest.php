<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 巡检：员工对照表超过 10 分钟没更新要报。真跑 ops/log-digest.php digest（临时根目录），再把它产出的记录送进写入口、从健康检查接口查出来 */
class LogDigestStaffMapTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = '/tmp/jdy2-sm'.bin2hex(random_bytes(4));
        mkdir($this->root.'/opt/jdy2/run/ops', 0700, true);
        mkdir($this->root.'/opt/jdy2/ops-service');
        touch($this->root.'/opt/jdy2/ops-service/artisan');
        file_put_contents($this->root.'/opt/jdy2/jdy2.conf', "JDY2_LOG_TOKEN_LOG_DIGEST=test\n");
    }

    protected function tearDown(): void
    {
        if (preg_match('#^/tmp/jdy2-sm[0-9a-f]{8}$#', $this->root) === 1) {
            (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    /** @return array<string, array{0: ?int, 1: int, 2: bool, 3: ?int}> 表里写的时间（几秒前，null = 旧格式没写）、文件修改时间（几秒前）、应否正常、应报几分钟 */
    public static function ages(): array
    {
        return [
            '刚写的' => [20, 20, true, 0],
            '9 分钟' => [540, 540, true, 9],
            '11 分钟' => [660, 660, false, 11],
            '拷来的旧文件：修改时间是新的' => [3600, 5, false, 60],
            '旧格式没写时间，按修改时间' => [null, 660, false, 11],
            '时间在将来' => [-900, -900, false, null],
        ];
    }

    #[DataProvider('ages')]
    public function test_age(?int $at, int $mtime, bool $ok, ?int $minutes): void
    {
        $now = time();
        $this->map(json_encode(['v' => 1, 'users' => ['9' => 1], 'off' => []] + ($at === null ? [] : ['at' => gmdate('c', $now - $at)])), $now - $mtime);
        $r = $this->record();
        $this->assertNotNull($r);
        $this->assertSame($ok, $r['ok'], $r['detail']);
        if ($minutes !== null) {
            $this->assertSame($minutes, $r['value']);
        }
    }

    public function test_missing_and_broken_are_reported(): void
    {
        $this->assertFalse($this->record()['ok']);
        $this->map('{"v":1,', time());
        $this->assertFalse($this->record()['ok']);
    }

    public function test_host_without_ops_service_is_not_checked(): void
    {
        unlink($this->root.'/opt/jdy2/ops-service/artisan');
        $this->assertNull($this->record());
    }

    public function test_alert_shows_in_health_list(): void
    {
        $this->map(json_encode(['v' => 1, 'at' => gmdate('c', time() - 660), 'users' => ['9' => 1], 'off' => []]), time() - 660);
        $r = $this->record();
        $this->ingest([$r], 'log-digest')->assertOk()->assertJsonPath('data.accepted', 1);
        $items = $this->getJson('/api/v1/log/admin/sys/health', $this->admin())->assertOk()->json('data.items');
        $hit = array_values(array_filter($items, fn ($i) => $i['target'] === $r['target']));
        $this->assertCount(1, $hit);
        $this->assertFalse((bool) $hit[0]['ok']);
        $this->assertStringContainsString('limit=10min', $hit[0]['detail']);
    }

    private function map(string $body, int $mtime): void
    {
        $f = $this->root.'/opt/jdy2/run/ops/staff-map.json';
        file_put_contents($f, $body);
        touch($f, $mtime);
    }

    /** 跑一轮巡检。写入口故意连不上，记录会留在待发目录里 @return array<string, mixed>|null */
    private function record(): ?array
    {
        $dir = $this->root.'/opt/jdy2/run/log-digest/pending';
        array_map('unlink', glob($dir.'/*.json') ?: []);
        $cmd = 'JDY2_DIGEST_ROOT='.escapeshellarg($this->root).' JDY2_DIGEST_LOG_URL=http://127.0.0.1:19499 '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('ops/log-digest.php')).' digest 2>&1';
        exec($cmd, $out);
        $files = glob($dir.'/*.json') ?: [];
        $this->assertNotEmpty($files, implode("\n", $out));
        foreach ($files as $f) {
            $j = json_decode((string) file_get_contents($f), true);
            foreach ($j['records'] ?? $j as $r) {
                if (is_array($r) && str_starts_with((string) ($r['target'] ?? ''), 'staff-map:')) {
                    return $r;
                }
            }
        }

        return null;
    }
}
