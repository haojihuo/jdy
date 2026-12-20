<?php

namespace Tests\Feature;

use App\Models\Survey;
use App\Models\SurveyFile;
use App\Models\SurveyResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 2026-12 安全审计的回归用例：Z-054（考试计时 / 答案）、Z-090（网关口令）、Z-098（限填）、Z-099（上传容量与清理）、
 * Z-159（SVG 内联）、Z-160（协议相对地址）。
 */
class AuditHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = ['X-Company-Id' => '2', 'X-User-Id' => '10', 'X-User-Name' => 'admin'];

    private const MEMBER = ['X-Company-Id' => '2', 'X-User-Id' => '11', 'X-User-Name' => 'm'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake(fn ($request) => str_contains($request->url(), '/internal/admin-perm/effective')
            ? Http::response(['permission_level' => 'admin', 'perm_keys' => ['survey']])
            : Http::response([], 404));
    }

    /** @return array<string, mixed> */
    private function exam(int $timeLimit = 10, string $reveal = 'answers'): array
    {
        return [
            'title' => '考试',
            'exam' => ['enabled' => true, 'timeLimit' => $timeLimit, 'passScore' => 60, 'reveal' => $reveal],
            'questions' => [
                ['id' => 'q1', 'type' => 'radio', 'title' => '单选', 'required' => true,
                    'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']],
                    'exam' => ['score' => 100, 'answer' => 'b', 'explanation' => '选 B']],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function plain(): array
    {
        return [
            'title' => '问卷',
            'questions' => [
                ['id' => 'q1', 'type' => 'radio', 'title' => '是否', 'required' => true, 'options' => [['id' => 'y', 'label' => '是'], ['id' => 'n', 'label' => '否']]],
                ['id' => 'q2', 'type' => 'file', 'title' => '附件', 'required' => false, 'props' => ['maxCount' => 5, 'accept' => 'any']],
            ],
        ];
    }

    private function publish(array $schema, array $settings = []): array
    {
        $res = $this->withHeaders(self::ADMIN)->postJson('/api/v1/survey/surveys', ['schema' => $schema, 'settings' => $settings])->assertCreated();
        $id = $res->json('data.id');
        $pub = $this->withHeaders(self::ADMIN)->postJson("/api/v1/survey/surveys/{$id}/publish")->assertOk();

        return [Survey::query()->findOrFail($id), $pub];
    }

    // ---------------------------------------------------------------- Z-054

    public function test_exam_start_time_is_server_side_and_survives_reissue(): void
    {
        [$s] = $this->publish($this->exam(), ['access' => 'login', 'limit_per' => 'user']);
        $first = $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/fill/{$s->code}/attempt")->assertOk();
        $this->assertNotEmpty($first->json('data.token'));
        $this->assertNotNull($first->json('data.deadline'));

        // 4 分钟后刷新页面重新领令牌：开考时间还是第一次的，计时不清零
        $this->travel(4)->minutes();
        $again = $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/fill/{$s->code}/attempt")->assertOk();
        $this->assertSame($first->json('data.started_at'), $again->json('data.started_at'));

        // 别人的令牌不能拿来交卷
        $this->withHeaders(self::ADMIN)->postJson("/api/v1/survey/fill/{$s->code}/responses", ['answers' => ['q1' => 'b'], 'attempt_token' => $again->json('data.token')])
            ->assertStatus(409);

        // 填写端谎报用时 1 秒：服务端按自己记的开考时间算（约 240 秒）
        $res = $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/fill/{$s->code}/responses", ['answers' => ['q1' => 'b'], 'attempt_token' => $again->json('data.token'), 'duration_sec' => 1])
            ->assertCreated();
        $this->assertGreaterThanOrEqual(240, SurveyResponse::query()->firstOrFail()->duration_sec);
        // 需登录 + 每人限一次 → 可以回标准答案
        $this->assertSame('B', $res->json('data.exam.items.0.correct'));
        $this->travelBack();
    }

    public function test_late_submission_is_recorded_as_timed_out(): void
    {
        [$s] = $this->publish($this->exam(10));
        $token = $this->postJson("/api/v1/survey-public/{$s->code}/attempt", ['device_id' => 'dev-aaaaaaaa'])->json('data.token');
        // 超过时限 + 宽限期才交、也没自称超时：照收，但记为超时，用时照实
        $this->travel(15)->minutes();
        $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'b'], 'attempt_token' => $token, 'device_id' => 'dev-aaaaaaaa'])
            ->assertCreated()->assertJsonPath('data.timed_out', true);
        $this->assertGreaterThanOrEqual(900, SurveyResponse::query()->firstOrFail()->duration_sec);
        $this->travelBack();
    }

    public function test_anonymous_exam_never_returns_answers_and_publish_warns(): void
    {
        [$s, $pub] = $this->publish($this->exam(0), ['limit_per' => 'device']);
        // 发布时如实提示：没有「需登录 + 每人限一次」，成绩不可靠、答案解析不会显示
        $codes = array_column($pub->json('warnings'), 'code');
        $this->assertContains('EXAM_NOT_LOGIN_LIMITED', $codes);
        $this->assertContains('EXAM_ANSWERS_HIDDEN', $codes);

        // 原来的攻击：交一次卷拿到全部答案，再换设备标识满分重考。现在第一步拿不到答案
        $res = $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'a'], 'device_id' => 'dev-aaaaaaaa'])->assertCreated();
        $res->assertJsonPath('data.exam.score', 0);
        $this->assertArrayNotHasKey('items', $res->json('data.exam'));
        $this->assertStringNotContainsString('选 B', $res->getContent());

        // 规范的考试不提示
        [, $ok] = $this->publish($this->exam(0), ['access' => 'login', 'limit_per' => 'user']);
        $this->assertSame([], $ok->json('warnings'));
    }

    // ---------------------------------------------------------------- Z-098

    public function test_limit_per_user_is_checked_inside_the_locked_transaction(): void
    {
        [$s] = $this->publish($this->plain(), ['access' => 'login', 'limit_per' => 'user']);
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/fill/{$s->code}/responses", ['answers' => ['q1' => 'y']])->assertCreated();
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/fill/{$s->code}/responses", ['answers' => ['q1' => 'y']])->assertStatus(409);
        $this->assertSame(1, SurveyResponse::query()->count());
        $this->assertSame(1, (int) $s->fresh()->response_count);

        // 结构性断言：加锁之后、写入之前必须再查一次（并发本身在 sqlite 内存库里测不出来）
        $src = (string) file_get_contents(app_path('Http/Controllers/FillController.php'));
        $lock = strpos($src, 'lockForUpdate()->find($survey->id)');
        $check = strpos($src, '$this->alreadySubmitted($locked, $request, $actor)');
        $create = strpos($src, 'SurveyResponse::query()->create(');
        $this->assertTrue($lock !== false && $check !== false && $create !== false && $lock < $check && $check < $create);
    }

    // ---------------------------------------------------------------- Z-099

    public function test_upload_is_capped_per_survey_and_orphans_are_purged(): void
    {
        [$s] = $this->publish($this->plain());
        config(['survey.max_storage_mb_per_survey' => 1]);
        $up = fn () => $this->post("/api/v1/survey-public/{$s->code}/files", ['question_id' => 'q2', 'file' => UploadedFile::fake()->create('a.pdf', 600, 'application/pdf')], ['Accept' => 'application/json']);
        $up()->assertCreated();
        // 第二个 600KB 会超过这份问卷 1MB 的上限
        $up()->assertStatus(507);
        $this->assertSame(1, SurveyFile::query()->count());

        // 25 小时后仍没随答卷提交 → 清理命令删掉文件和记录；已关联答卷的不动
        $orphan = SurveyFile::query()->firstOrFail();
        $kept = SurveyFile::query()->create(['file_id' => 'fkept000000000000000', 'survey_id' => $s->id, 'company_id' => 2, 'question_id' => 'q2',
            'response_id' => 1, 'path' => "survey/2/{$s->id}/kept.bin", 'name' => 'k', 'size' => 1]);
        Storage::disk('local')->put($kept->path, 'x');
        $this->travel(25)->hours();
        $this->artisan('survey:purge-files', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('local')->assertExists($orphan->path);
        $this->artisan('survey:purge-files')->assertSuccessful();
        Storage::disk('local')->assertMissing($orphan->path);
        Storage::disk('local')->assertExists($kept->path);
        $this->assertSame(['fkept000000000000000'], SurveyFile::query()->pluck('file_id')->all());
        $this->travelBack();
    }

    public function test_upload_route_has_its_own_rate_limit(): void
    {
        [$s] = $this->publish($this->plain());
        config(['survey.upload_rate_per_minute' => 2]);
        $up = fn () => $this->post("/api/v1/survey-public/{$s->code}/files", ['question_id' => 'q2', 'file' => UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')], ['Accept' => 'application/json']);
        $up()->assertCreated();
        $up()->assertCreated();
        $up()->assertStatus(429);
    }

    public function test_deleting_a_response_removes_its_files(): void
    {
        [$s] = $this->publish($this->plain());
        $fid = $this->post("/api/v1/survey-public/{$s->code}/files", ['question_id' => 'q2', 'file' => UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')])->json('data.file_id');
        $rid = $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'y', 'q2' => [$fid]]])->assertCreated()->json('data.id');
        $path = SurveyFile::query()->firstOrFail()->path;
        $this->withHeaders(self::ADMIN)->deleteJson("/api/v1/survey/surveys/{$s->id}/responses/{$rid}")->assertOk();
        $this->assertSame(0, SurveyFile::query()->count());
        Storage::disk('local')->assertMissing($path);
    }

    // ---------------------------------------------------------------- Z-159 / Z-160

    public function test_svg_is_never_served_inline(): void
    {
        [$s] = $this->publish($this->plain());
        $svg = UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $fid = $this->post("/api/v1/survey-public/{$s->code}/files", ['question_id' => 'q2', 'file' => $svg])->assertCreated()->json('data.file_id');
        $res = $this->withHeaders(self::ADMIN)->get("/api/v1/survey/files/{$fid}?inline=1")->assertOk();
        $this->assertStringStartsWith('attachment', (string) $res->headers->get('Content-Disposition'));
        $res->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_protocol_relative_urls_are_dropped(): void
    {
        foreach (['//evil.example/x', '/\\evil.example/x', 'javascript:alert(1)'] as $bad) {
            $res = $this->withHeaders(self::ADMIN)->postJson('/api/v1/survey/surveys', ['schema' => $this->plain() + ['ending' => ['message' => 'ok', 'redirectUrl' => $bad]]])->assertCreated();
            $this->assertStringNotContainsString('evil.example', json_encode($res->json('data.schema.ending')), $bad);
            $this->assertStringNotContainsString('javascript:', json_encode($res->json('data.schema.ending')), $bad);
        }
        $ok = $this->withHeaders(self::ADMIN)->postJson('/api/v1/survey/surveys', ['schema' => $this->plain() + ['ending' => ['message' => 'ok', 'redirectUrl' => 'https://good.example/a']]])->assertCreated();
        $this->assertStringContainsString('good.example', json_encode($ok->json('data.schema.ending')));
    }

    // ---------------------------------------------------------------- Z-090

    public function test_gateway_token_is_logged_only_by_default_and_enforced_when_switched_on(): void
    {
        // 默认（开关关）：不带口令照常处理，只记日志
        $this->assertFalse(config('survey.gateway_token_enforce'));
        $this->withHeaders(self::ADMIN)->getJson('/api/v1/survey/surveys')->assertOk();

        config(['survey.gateway_token_enforce' => true, 'survey.gateway_token' => 'unit-test-gateway-token']);
        $this->withHeaders(self::ADMIN)->getJson('/api/v1/survey/surveys')->assertStatus(401)->assertJson(['code' => 'GATEWAY_TOKEN_REQUIRED']);
        $this->withHeaders(self::ADMIN + ['X-Gateway-Internal-Token' => 'wrong'])->getJson('/api/v1/survey/surveys')->assertStatus(401);
        $this->withHeaders(self::ADMIN + ['X-Gateway-Internal-Token' => 'unit-test-gateway-token'])->getJson('/api/v1/survey/surveys')->assertOk();

        // 开关打开但本服务没配口令：拒绝，不放行
        config(['survey.gateway_token' => '']);
        $this->withHeaders(self::ADMIN + ['X-Gateway-Internal-Token' => ''])->getJson('/api/v1/survey/surveys')->assertStatus(401);
    }

    // ================================================================ 第二轮：复核 R2-14

    public function test_r2_14_exam_attempt_and_device_limit_require_an_identity(): void
    {
        [$s] = $this->publish($this->exam(10));
        // 不带设备标识领不到开考令牌
        $this->postJson("/api/v1/survey-public/{$s->code}/attempt")->assertStatus(422);
        // 甲设备领的令牌，乙设备（或不带标识）不能拿来交卷
        $token = $this->postJson("/api/v1/survey-public/{$s->code}/attempt", ['device_id' => 'dev-aaaaaaaa'])->json('data.token');
        $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'b'], 'attempt_token' => $token, 'device_id' => 'dev-bbbbbbbb'])->assertStatus(409);
        $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'b'], 'attempt_token' => $token])->assertStatus(409);
        // 同一设备临交卷前再领一枚：开考时间还是第一次的
        $this->travel(5)->minutes();
        $again = $this->postJson("/api/v1/survey-public/{$s->code}/attempt", ['device_id' => 'dev-aaaaaaaa']);
        $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'b'], 'attempt_token' => $again->json('data.token'), 'device_id' => 'dev-aaaaaaaa'])->assertCreated();
        $this->assertGreaterThanOrEqual(300, SurveyResponse::query()->firstOrFail()->duration_sec);
        $this->travelBack();

        // 按设备限填的问卷：不带设备标识不收
        [$p] = $this->publish($this->plain(), ['limit_per' => 'device']);
        $this->postJson("/api/v1/survey-public/{$p->code}/responses", ['answers' => ['q1' => 'y']])->assertStatus(422);
        $this->postJson("/api/v1/survey-public/{$p->code}/responses", ['answers' => ['q1' => 'y'], 'device_id' => 'dev-aaaaaaaa'])->assertCreated();
        $this->postJson("/api/v1/survey-public/{$p->code}/responses", ['answers' => ['q1' => 'y'], 'device_id' => 'dev-aaaaaaaa'])->assertStatus(409);
    }

    public function test_r2_14_unreliable_exam_returns_score_only_without_counts(): void
    {
        [$s] = $this->publish($this->exam(0, 'score'));
        $res = $this->postJson("/api/v1/survey-public/{$s->code}/responses", ['answers' => ['q1' => 'a'], 'device_id' => 'dev-aaaaaaaa'])->assertCreated();
        $this->assertSame(0, $res->json('data.exam.score'));
        $this->assertArrayNotHasKey('counts', $res->json('data.exam'));
        $this->assertArrayNotHasKey('items', $res->json('data.exam'));
    }
}
