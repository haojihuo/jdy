<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 存量 AI 托管系统的表单补默认发布权限：缺的补「全员 · 本人数据」，配过的不动，仪表盘 / 聚合页不碰。
 */
class BackfillFormPublishCommandTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{method: string, url: string, body: array<string, mixed>}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['atomic.company_url' => 'http://company.stub']);

        Http::fake(function (ClientRequest $request) {
            $body = json_decode($request->body() ?: '[]', true);
            $this->calls[] = ['method' => $request->method(), 'url' => $request->url(), 'body' => is_array($body) ? $body : []];

            if (str_ends_with($request->url(), '/columns/tree')) {
                return Http::response([
                    ['id' => 1, 'name' => '基础', 'node_type' => 'group', 'children' => [
                        ['id' => 2, 'name' => '设备台账', 'node_type' => 'form'],
                        ['id' => 3, 'name' => '异常处理单', 'node_type' => 'flow_form'],
                        ['id' => 4, 'name' => '驾驶舱', 'node_type' => 'dashboard'],
                    ]],
                ], 200);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/columns/3/publish')) {
                return Http::response(['id' => 7, 'scopes' => [['data_scope' => 'manage_all', 'member_scope' => 'all']]], 200);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), '/publish')) {
                return Http::response(['id' => null, 'scopes' => []], 200);
            }

            return Http::response(['id' => 9, 'status' => 1], 200);
        });
    }

    public function test_it_publishes_only_the_forms_without_a_record(): void
    {
        $this->managedSession(1);

        $this->artisan('ai:backfill-form-publish', ['--company' => 1, '--system' => 1])
            ->expectsOutputToContain('设备台账 (#2)：已补')
            ->expectsOutputToContain('异常处理单 (#3)：已有权限，跳过')
            ->expectsOutputToContain('补齐 1 张，保留 1 张，失败 0 张')
            ->assertSuccessful();

        $puts = array_values(array_filter($this->calls, static fn (array $c): bool => $c['method'] === 'PUT'));
        $this->assertCount(1, $puts);
        $this->assertSame('http://company.stub/api/v1/system-apps/1/columns/2/publish', $puts[0]['url']);
        $this->assertSame('2', $puts[0]['body']['form_key']);
        $this->assertSame([['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0]], $puts[0]['body']['scopes']);
        // 仪表盘不碰
        $this->assertStringNotContainsString('/columns/4/', implode("\n", array_column($this->calls, 'url')));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->managedSession(1);

        $this->artisan('ai:backfill-form-publish', ['--dry-run' => true])
            ->expectsOutputToContain('缺权限，将补')
            ->assertSuccessful();

        $this->assertSame([], array_filter($this->calls, static fn (array $c): bool => $c['method'] === 'PUT'));
    }

    private function managedSession(int $appId): void
    {
        AiGenSession::query()->create([
            'company_id' => 1,
            'user_id' => 1,
            'mode' => SessionMode::Studio->value,
            'stage' => Stage::Precheck->value,
            'status' => SessionStatus::Active->value,
            'title' => '设备点检',
            'intent_text' => 't',
            'target_system_app_id' => $appId,
        ]);
    }
}
