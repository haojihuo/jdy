<?php

namespace Tests\Feature;

use App\Domain\Oss\OssFileService;
use App\Models\OssFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 归属接口、已引用标记、本人回收站（S06-1 / S06-4，overlay 新增文件） */
class Jdy2FileAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // 测试里应用先由命令行内核启动，HTTP 内核后建时会把 api 组重置；真实请求的顺序相反，所以这里补挂一次
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        \Illuminate\Support\Facades\Route::pushMiddlewareToGroup('api', \App\Http\Middleware\Jdy2OssServiceGuard::class);
        Storage::fake('public');
        Storage::fake('local');
        config(['oss.raw_token' => 'raw-secret-for-test']);
    }

    private function file(string $domain, string $name = 'a.png', int $by = 5): OssFile
    {
        return app(OssFileService::class)->upload(['enterprise_id' => 12, 'biz_domain' => $domain, 'biz_id' => 'b', 'operator_id' => $by], UploadedFile::fake()->image($name));
    }

    public function test_owner_mark_used_and_own_recycle_bin(): void
    {
        $f = $this->file('cube-form');
        $g = $this->file('cube-form', 'b.png', 6);
        $own = '/api/v1/internal/jdy2/oss/files/'.$f->id.'/owner';
        $this->getJson($own)->assertOk()->assertJson(['created_by' => 5, 'object_key' => $f->object_key, 'used' => false]);
        $this->postJson('/api/v1/internal/jdy2/oss/files/mark-used', ['enterprise_id' => 13, 'keys' => [$f->object_key]])->assertJsonPath('marked', 0);
        $this->postJson('/api/v1/internal/jdy2/oss/files/mark-used', ['enterprise_id' => 12, 'keys' => [$f->object_key], 'ids' => [$g->id]])->assertJsonPath('marked', 2);
        $this->getJson($own)->assertJsonPath('used', true);
        app(OssFileService::class)->deleteToRecycle($f->id);
        app(OssFileService::class)->deleteToRecycle($g->id);
        $this->getJson('/api/v1/internal/jdy2/oss/recycle-bin?enterprise_id=12&created_by=6')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $g->id);
    }

    public function test_existing_rows_count_as_used_after_migration(): void
    {
        $f = $this->file('cube-form');
        $m = require base_path('database/migrations/2026_12_16_200001_add_jdy2_file_access_columns.php');
        $m->down();
        $m->up();
        $m->up();
        $this->assertNotNull(DB::table('oss_files')->where('id', $f->id)->value('jdy2_used_at'));
    }
}
