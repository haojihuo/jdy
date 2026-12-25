<?php

namespace Tests\Feature;

use App\Docgen\Auto\TriggerRunner;
use App\Docgen\Auto\TriggerScanner;
use App\Docgen\Generate\JobRunner;
use App\Docgen\Writeback\WritebackRunner;
use App\Models\DgTrigger;
use App\Models\DgWriteback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/** 系统关闭与删除（契约 product/60 §4）：规则两头的系统关了、删了，后台不再生成、不再回写；恢复以后点重试能接上。 */
class DocgenSystemShutTest extends TestCase
{
    use RefreshDatabase;

    private const R1 = 'cccccccccccccccccccc0001';

    private FakePlatform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = new FakePlatform;
        $this->platform->install();
        $this->platform->addRecord(1, 190, self::R1, 1, ['r_no' => 'ZG0001', 'title' => '配电箱门未关', 'handler' => ['id' => 102, 'name' => 'b'], 'checker' => ['id' => 103, 'name' => 'c'], 'result' => '已整改']);
    }

    private function api(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, '/api/v1/docgen'.$uri, $data, ['X-Docgen-Gateway-Token' => FakePlatform::TOKEN, 'X-Company-Id' => '1', 'X-User-Id' => '1']);
    }

    private function rule(array $input): int
    {
        $id = $this->api('POST', '/rules', $input)->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$id}/enable")->assertOk();

        return $id;
    }

    private function shut(?array $state): void
    {
        $this->platform->shut = $state === null ? null : [1 => $state + ['names' => [4 => '安全管理']]];
        Cache::flush();
    }

    private function triggers(): void
    {
        for ($r = app(TriggerRunner::class); ($t = $r->claim()) !== null;) {
            $r->run($t);
        }
    }

    private function jobs(): void
    {
        for ($r = app(JobRunner::class); ($j = $r->claim()) !== null;) {
            $r->run($j);
        }
    }

    private function finishFlow(): void
    {
        $this->platform->finishFlow(1, 4, 190, self::R1);
        app(TriggerScanner::class)->scan(300);
    }

    private function trigger(): DgTrigger
    {
        return DgTrigger::acrossCompanies()->firstOrFail();
    }

    public function test_closed_before_processing_then_reopened_and_retried(): void
    {
        $this->rule(FakePlatform::rectifyToCheck());
        $this->finishFlow();
        $this->shut(['closed' => [4]]);
        $this->triggers();
        $this->jobs();
        $this->assertCount(0, $this->platform->creates);
        $this->assertSame('failed', $this->trigger()->status);
        $this->assertStringContainsString('系统「安全管理」已关闭', $this->trigger()->reason);

        $this->shut([]);
        $this->api('POST', '/triggers/'.$this->trigger()->id.'/retry')->assertOk();
        $this->triggers();
        $this->jobs();
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame('done', $this->trigger()->status);
    }

    public function test_closed_after_queueing_creates_nothing(): void
    {
        $this->rule(FakePlatform::rectifyToCheck());
        $this->finishFlow();
        $this->triggers();
        $this->assertSame('queued', $this->trigger()->status);
        $this->shut(['closed' => [4]]);
        $this->jobs();
        $this->assertCount(0, $this->platform->creates);
        $this->assertStringContainsString('已关闭', $this->trigger()->reason);
    }

    public function test_deleted_system_is_skipped_for_good(): void
    {
        $this->rule(FakePlatform::rectifyToCheck());
        $this->finishFlow();
        $this->shut(['gone' => [4]]);
        $this->triggers();
        $this->jobs();
        $this->assertCount(0, $this->platform->creates);
        $this->assertSame('skipped', $this->trigger()->status);
        $this->assertStringContainsString('已删除', $this->trigger()->reason);
    }

    public function test_unknown_state_waits_instead_of_guessing(): void
    {
        $this->rule(FakePlatform::rectifyToCheck());
        $this->finishFlow();
        $this->shut(null);
        $this->triggers();
        $this->assertSame('pending', $this->trigger()->status);
        $this->assertCount(0, $this->platform->creates);
    }

    public function test_writeback_is_skipped(): void
    {
        $this->rule(FakePlatform::rectifyToCheck(['config' => ['writebacks' => [['on' => 'generated', 'to' => ['kind' => 'source'],
            'sets' => [['field' => 'made', 'value' => ['kind' => 'count', 'of' => 'generated']]]]]]]));
        $this->finishFlow();
        $this->triggers();
        $this->jobs();
        $this->assertCount(1, $this->platform->creates);
        $this->shut(['closed' => [4]]);
        for ($r = app(WritebackRunner::class); ($w = $r->claim()) !== null;) {
            $r->run($w);
        }
        $this->assertCount(0, $this->platform->writes);
        $this->assertSame('skipped', DgWriteback::acrossCompanies()->firstOrFail()->status);
    }

    public function test_manual_generation_is_refused(): void
    {
        $id = $this->rule(FakePlatform::rectifyToCheck(['config' => ['manual' => ['enabled' => true]]]));
        $this->shut(['closed' => [4]]);
        $r = $this->api('POST', '/preview', ['rule_id' => $id, 'record_ids' => [self::R1]])->assertStatus(409);
        $this->assertStringContainsString('已关闭', (string) $r->getContent().$r->json('message'));
    }
}
