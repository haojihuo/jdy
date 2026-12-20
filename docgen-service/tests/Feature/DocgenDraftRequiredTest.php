<?php

namespace Tests\Feature;

use App\Docgen\Generate\JobRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * 「生成的是草稿」时目标表单的必填项可以空着（R2，12-17）：
 * 表单服务存草稿不查必填，页面 / 手机上「提交」时才查（PC use-system-manage-page.ts validateRowDialogBeforeSubmit、
 * 移动端 pages/runtime/form/index.vue validateForm），所以空着的必填项一定要收到草稿的人补齐才提交得了。
 * 直接提交的规则照旧：每个必填项都要有来源、来源是空的那一张不生成。
 */
class DocgenDraftRequiredTest extends TestCase
{
    use RefreshDatabase;

    private const SNAP = 'aaaaaaaaaaaaaaaaaaaa0001';

    private FakePlatform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = new FakePlatform;
        $this->platform->install();
    }

    private function api(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, '/api/v1/docgen'.$uri, $data, [
            'X-Docgen-Gateway-Token' => FakePlatform::TOKEN,
            'X-Company-Id' => '1',
            'X-User-Id' => '1',
        ]);
    }

    /** 隐患单的必填项「description」不配来源 */
    private static function withoutDescription(string $submitMode): array
    {
        $input = FakePlatform::ruleInput(['config' => ['submit_mode' => $submitMode]]);
        $input['config']['mappings'] = array_values(array_filter($input['config']['mappings'], static fn (array $m): bool => $m['target'] !== 'description'));

        return $input;
    }

    private function generate(int $ruleId, array $rows): TestResponse
    {
        $this->platform->addSnap(1, self::SNAP, 1, $rows);
        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $keys = array_column(array_filter($preview->json('items'), static fn (array $i): bool => $i['status'] === 'new'), 'key');
        if ($keys !== []) {
            $this->api('POST', '/run', ['run_token' => $preview->json('run_token'), 'keys' => $keys])->assertCreated();
            $runner = app(JobRunner::class);
            while (($job = $runner->claim()) !== null) {
                $runner->run($job);
            }
        }

        return $preview;
    }

    public function test_submit_mode_still_requires_every_required_field(): void
    {
        $errors = $this->api('POST', '/rules', self::withoutDescription('submit'))->assertStatus(422)->json('errors');
        $this->assertStringContainsString('必填字段还没有配来源', implode('|', $errors));
    }

    public function test_draft_mode_saves_with_a_warning_and_generates_drafts_with_the_required_field_blank(): void
    {
        $saved = $this->api('POST', '/rules', self::withoutDescription('draft'))->assertCreated();
        $this->assertStringContainsString('草稿里会空着，由收到草稿的人补齐后才能提交：description', implode('|', $saved->json('warnings')));
        $id = $saved->json('rule.id');
        $this->api('POST', "/rules/{$id}/enable")->assertOk();

        $preview = $this->generate($id, [['h_description' => '配电箱门未关', 'h_category' => '电气安全', 'h_risk_level' => '较大']]);
        $preview->assertJsonPath('new_count', 1);

        $this->assertCount(1, $this->platform->creates);
        $made = $this->platform->creates[0];
        $this->assertSame('draft', $made['submit_mode']);
        $this->assertArrayNotHasKey('description', $made['root_values']);
        $this->assertSame('较大', $made['root_values']['risk_level']);
    }

    public function test_required_field_empty_in_the_source_blocks_submit_mode_but_not_draft_mode(): void
    {
        $row = [['h_description' => '', 'h_category' => '电气安全', 'h_risk_level' => '较大']];

        $submitId = $this->api('POST', '/rules', FakePlatform::ruleInput())->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$submitId}/enable")->assertOk();
        $this->generate($submitId, $row)->assertJsonPath('new_count', 0)->assertJsonPath('items.0.status', 'invalid');
        $this->assertCount(0, $this->platform->creates);

        $this->api('POST', "/rules/{$submitId}/disable")->assertOk();
        $draftId = $this->api('POST', '/rules', FakePlatform::ruleInput(['name' => '草稿', 'config' => ['submit_mode' => 'draft']]))->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$draftId}/enable")->assertOk();
        $this->generate($draftId, $row)->assertJsonPath('new_count', 1);
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame('draft', $this->platform->creates[0]['submit_mode']);
    }
}
