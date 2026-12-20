<?php

namespace Tests\Feature;

use App\Domain\Oss\OssFileService;
use App\Models\OssFile;
use App\Support\Jdy2FileLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 附件地址出口、归属接口、上传检查（S06-1 / S06-10 / S06-13，overlay 新增文件） */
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
        config(['oss.raw_token' => 'raw-secret-for-test', 'jdy2_oss.link_mode' => 'enforce']);
    }

    private function file(string $domain, string $name = 'a.png', int $by = 5): OssFile
    {
        return app(OssFileService::class)->upload(['enterprise_id' => 12, 'biz_domain' => $domain, 'biz_id' => 'b', 'operator_id' => $by], UploadedFile::fake()->image($name));
    }

    private function link(OssFile $f, int $ttl = 600): string
    {
        return '/storage/'.$f->object_key.'?jt='.Jdy2FileLink::sign($f->object_key, time() + $ttl);
    }

    public function test_link_needs_a_live_signature_of_its_own(): void
    {
        $a = $this->file('cube-form');
        $b = $this->file('cube-form');
        $res = $this->get($this->link($a))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));
        $this->get('/storage/'.$a->object_key)->assertStatus(403);
        $this->get($this->link($a, -1))->assertStatus(403);
        $this->get('/storage/'.$b->object_key.'?'.explode('?', $this->link($a))[1])->assertStatus(403);
        $this->get($this->link($a).'x')->assertStatus(403);
        $this->get('/storage/'.$a->object_key.'?jt[]=1')->assertStatus(403);
    }

    public function test_log_mode_still_serves_old_links_except_private_kinds(): void
    {
        config(['jdy2_oss.link_mode' => 'log']);
        $this->get('/storage/'.$this->file('cube-form')->object_key)->assertOk();
        $sig = $this->file('approval-signature');
        $this->get('/storage/'.$sig->object_key)->assertStatus(403);
        $this->get($this->link($sig))->assertOk();
    }

    public function test_public_material_needs_no_signature_and_deleted_files_are_gone(): void
    {
        $icon = $this->file('system-app');
        $this->assertStringContainsString('public', (string) $this->get('/storage/'.$icon->object_key)->assertOk()->headers->get('Cache-Control'));
        $f = $this->file('cube-form');
        $url = $this->link($f);
        $this->get($url)->assertOk();
        app(OssFileService::class)->deleteToRecycle($f->id);
        $this->get($url)->assertStatus(404);
        app(OssFileService::class)->restore($f->id);
        $this->get($url)->assertOk();
    }

    public function test_unknown_old_file_bad_path_and_accel(): void
    {
        Storage::disk('public')->put('12/cube-form/x/2020/01/01/a.txt', 'old');
        $this->get('/storage/12/cube-form/x/2020/01/01/a.txt')->assertStatus(403);
        config(['jdy2_oss.link_mode' => 'log']);
        $this->get('/storage/12/cube-form/x/2020/01/01/a.txt')->assertOk()->assertHeader('Content-Disposition', 'attachment');
        $this->get('/storage/../.env')->assertStatus(404);
        $this->get('/storage/12/..%2f..%2f.env')->assertStatus(404);
        $f = $this->file('cube-form');
        $this->call('GET', $this->link($f), [], [], [], ['JDY2_ACCEL' => '1'])->assertOk()->assertHeader('X-Accel-Redirect', '/_jdy2_files/public/'.$f->object_key);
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

    public function test_upload_checks(): void
    {
        $up = fn (string $name, string $body, string $domain = 'cube-form') => $this->post('/api/v1/oss/files', [
            'enterprise_id' => 12, 'biz_domain' => $domain, 'file' => UploadedFile::fake()->createWithContent($name, $body),
        ], ['Accept' => 'application/json', 'X-Company-Id' => '12']);
        $up('a.txt', str_repeat(' ', 5000).'<html><script>alert(1)</script></html>')->assertStatus(422);
        $up('a.txt', str_repeat("\n", 300000)."<!-- x -->\n<!DOCTYPE html><p>x")->assertStatus(422);
        $up('a.mht', "MIME-Version: 1.0\n")->assertStatus(422);
        $up('a.txt', '说明：先写 <b> 再写正文')->assertStatus(201);
        $up('a.txt', 'sign', 'approval-signature')->assertStatus(422);
        $this->getJson('/api/v1/oss/files/1abc', ['X-Company-Id' => '12'])->assertStatus(404);
    }
}
