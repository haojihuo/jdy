<?php

namespace Tests\Feature;

use App\Models\OssFile;
use App\Support\Jdy2ChunkUploads;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 大文件分片上传（overlay 新增文件）。跑法：php artisan test --filter=Jdy2ChunkUploadTest */
class Jdy2ChunkUploadTest extends TestCase
{
    use RefreshDatabase;

    private const MB = 1048576;

    private string $dir;

    private int $storageLimit = -1;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        $this->dir = sys_get_temp_dir().'/jdy2-chunk-'.bin2hex(random_bytes(4));
        config([
            'jdy2_billing.enabled' => true, 'jdy2_billing.url' => 'http://billing.test', 'jdy2_billing.token' => 't',
            'jdy2_oss.chunk_dir' => $this->dir, 'jdy2_oss.chunk_part_mb' => 1, 'jdy2_oss.chunk_reserve_free_mb' => 0,
        ]);
        Http::fake(function ($r) {
            if (str_contains($r->url(), '/entitlements/')) {
                return Http::response(['code' => 'OK', 'message' => 'ok', 'data' => ['exempt' => false, 'enforce' => true, 'features' => [], 'meters' => [
                    'single_file_mb' => ['type' => 'CAP', 'limit' => 5], 'storage_mb' => ['type' => 'STOCK', 'limit' => $this->storageLimit],
                ]]]);
            }

            return Http::response(['code' => 'QUOTA_EXCEEDED', 'message' => '额度不足', 'data' => []], 402);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function as(int $company = 7, int $user = 3): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user, 'Accept' => 'application/json'];
    }

    private function start(int $size, array $extra = [], ?array $headers = null): TestResponse
    {
        return $this->postJson('/api/v1/oss/uploads', $extra + ['filename' => '现场录像.zip', 'size' => $size, 'biz_domain' => 'cube-form', 'biz_id' => '1-2-attachment'], $headers ?? $this->as());
    }

    private function part(string $id, int $n, string $bytes, ?array $headers = null): TestResponse
    {
        return $this->post("/api/v1/oss/uploads/$id/parts/$n", ['part' => UploadedFile::fake()->createWithContent('part.bin', $bytes)], $headers ?? $this->as());
    }

    public function test_parts_in_any_order_become_one_file(): void
    {
        $body = random_bytes(2 * self::MB + 123);
        $r = $this->start(strlen($body))->assertStatus(201)->assertJson(['part_size' => self::MB, 'parts' => 3]);
        $id = $r->json('upload_id');
        $this->part($id, 3, substr($body, 2 * self::MB))->assertOk();
        $this->part($id, 1, substr($body, 0, self::MB))->assertOk();
        $this->postJson("/api/v1/oss/uploads/$id/complete", [], $this->as())->assertStatus(409)->assertJson(['missing' => [2]]);
        $this->part($id, 2, substr($body, self::MB, self::MB))->assertOk();
        $this->part($id, 2, substr($body, self::MB, self::MB))->assertOk(); // 重发同一片

        $done = $this->postJson("/api/v1/oss/uploads/$id/complete", [], $this->as())->assertStatus(201)
            ->assertJson(['enterprise_id' => 7, 'origin_filename' => '现场录像.zip', 'size' => strlen($body), 'checksum' => hash('sha256', $body), 'created_by' => 3, 'visibility' => 'private']);
        $this->assertSame($body, Storage::disk('public')->get($done->json('object_key')));
        $this->assertFileDoesNotExist("$this->dir/$id/data");

        // 网络断了再点一次「完成」：同一条记录，不会多出一个文件
        $this->postJson("/api/v1/oss/uploads/$id/complete", [], $this->as())->assertStatus(201)->assertJson(['id' => $done->json('id')]);
        $this->assertSame(1, OssFile::query()->count());
    }

    public function test_other_company_or_user_cannot_touch_it(): void
    {
        $id = $this->start(10)->json('upload_id');
        foreach ([$this->as(8, 3), $this->as(7, 4)] as $other) {
            $this->part($id, 1, str_repeat('a', 10), $other)->assertStatus(404);
            $this->postJson("/api/v1/oss/uploads/$id/complete", [], $other)->assertStatus(404);
            $this->deleteJson("/api/v1/oss/uploads/$id", [], $other)->assertOk();
        }
        $this->assertDirectoryExists("$this->dir/$id");
        $this->start(10, [], ['Accept' => 'application/json'])->assertStatus(403);
        $this->postJson('/api/v1/oss/uploads/../../etc/complete', [], $this->as())->assertStatus(404);
    }

    public function test_limits_and_types_are_checked_before_any_byte(): void
    {
        $this->start(6 * self::MB)->assertStatus(402)->assertJson(['code' => 'QUOTA_EXCEEDED']);
        foreach (['shell.PHP', 'a.html', 'b.svg'] as $bad) {
            $this->start(10, ['filename' => $bad])->assertStatus(422);
        }
        $this->start(0)->assertStatus(422);
        $this->assertSame([], glob($this->dir.'/*') ?: []);
    }

    public function test_storage_quota_counts_uploads_in_progress(): void
    {
        $this->storageLimit = 6;
        $this->start(4 * self::MB)->assertStatus(201);
        $this->start(4 * self::MB)->assertStatus(402);
    }

    public function test_bad_content_is_refused_and_removed(): void
    {
        $body = '<?php echo 1;';
        $id = $this->start(strlen($body), ['filename' => 'a.txt'])->json('upload_id');
        $this->part($id, 1, $body)->assertOk();
        $this->postJson("/api/v1/oss/uploads/$id/complete", [], $this->as())->assertStatus(422);
        $this->assertDirectoryDoesNotExist("$this->dir/$id");
        $this->assertSame(0, OssFile::query()->count());

        // 合同附件仍按合同的规则核对内容
        $id = $this->start(5, ['filename' => 'a.pdf', 'biz_domain' => 'company-contract'])->json('upload_id');
        $this->part($id, 1, 'hello')->assertOk();
        $this->postJson("/api/v1/oss/uploads/$id/complete", [], $this->as())->assertStatus(422);
    }

    public function test_wrong_part_is_refused(): void
    {
        $id = $this->start(self::MB + 5)->json('upload_id');
        $this->part($id, 1, 'short')->assertStatus(422);
        $this->part($id, 2, 'sixsix')->assertStatus(422);
        $this->part($id, 3, 'x')->assertStatus(422);
        $this->part($id, 0, 'x')->assertStatus(422);
    }

    public function test_per_user_cap_abort_and_expiry(): void
    {
        config(['jdy2_oss.chunk_max_per_user' => 2]);
        $a = $this->start(10)->json('upload_id');
        $b = $this->start(10)->json('upload_id');
        $this->start(10)->assertStatus(429);
        $this->start(10, [], $this->as(7, 4))->assertStatus(201);
        $this->deleteJson("/api/v1/oss/uploads/$a", [], $this->as())->assertOk();
        $this->start(10)->assertStatus(201);
        touch("$this->dir/$b/meta.json", time() - 3 * 3600);
        Jdy2ChunkUploads::sweep(1, 1);
        $this->assertDirectoryDoesNotExist("$this->dir/$b");
        $this->part($b, 1, str_repeat('a', 10))->assertStatus(404);
    }

    public function test_full_disk_is_refused(): void
    {
        config(['jdy2_oss.chunk_reserve_free_mb' => 1 << 40]);
        $this->start(10)->assertStatus(503);
    }
}
