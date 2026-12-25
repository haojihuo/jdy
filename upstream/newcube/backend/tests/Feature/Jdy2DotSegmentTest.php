<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 路径里单独的「.」「..」段：HTTP 客户端转发时会合并掉，守卫看到的和下游执行的不是同一个地址，所以在最前面就拒掉 */
class Jdy2DotSegmentTest extends TestCase
{
    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    public function test_dot_segments_are_rejected_before_anything_else(): void
    {
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        Http::fake();
        foreach (['survey', 'pages', 'market', 'partner', 'billing', 'ai-generator', 'website', 'docgen', 'ops', 'log-center', 'nothing-here'] as $s) {
            foreach (['./admin/x', '%2e/admin/x', '%2E/admin/x', '../admin/x', '%2e%2e/admin/x', '.%2e/admin/x', 'admin/x/.', 'admin/x/..', 'a/././b', 'a%2f.%2fadmin'] as $p) {
                foreach (['GET', 'POST', 'DELETE'] as $m) {
                    // 路由本身就限死了格式的（ops 等）根本配不上路由，直接 404
                    $this->assertContains($this->json($m, '/api/v1/'.$s.'/'.$p)->getStatusCode(), in_array($s, ['ops', 'log-center', 'nothing-here'], true) ? [400, 404, 405] : [400], "$m $s/$p");
                }
            }
        }
        Http::assertNothingSent();
    }

    /** 名字里带点的正常地址不受影响 */
    public function test_names_containing_dots_pass(): void
    {
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => []])]);
        foreach (['survey/a.b', 'market/products/com.jdy.safety', 'pages/file..name', 'website/.well-known', 'docgen/v1.0/x', 'website/a...b', 'pages/...', 'survey/x.json'] as $p) {
            $this->assertNotSame('BAD_PATH', $this->getJson('/api/v1/'.$p)->json('code'), $p);
        }
    }
}
