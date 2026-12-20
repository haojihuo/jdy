<?php

namespace Tests\Feature;

use App\Models\Survey;
use App\Models\SurveyFile;
use App\Models\SurveyResponse;
use Database\Seeders\TemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class SurveyFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = ['X-Company-Id' => '2', 'X-User-Id' => '10', 'X-User-Name' => 'admin'];

    private const MEMBER = ['X-Company-Id' => '2', 'X-User-Id' => '11', 'X-User-Name' => '%E5%B0%8F%E6%98%8E'];

    private const OTHER_COMPANY = ['X-Company-Id' => '3', 'X-User-Id' => '30', 'X-User-Name' => 'other'];

    private const EMPLOYEE = ['X-Company-Id' => '2', 'X-User-Id' => '12', 'X-User-Name' => 'e'];

    private const ADMIN_NO_SURVEY = ['X-Company-Id' => '2', 'X-User-Id' => '13', 'X-User-Name' => 'a2'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake(function ($request) {
            // company-service（R1 起问卷管理要「AI 应用权限 → 问卷管理」）：
            // 10、11、30 是勾了问卷管理的管理员；12 是普通员工；13 是没勾问卷管理的管理员
            if (str_contains($request->url(), '/internal/admin-perm/effective')) {
                $uid = (int) ($request->data()['user_id'] ?? 0);

                return Http::response(match ($uid) {
                    12 => ['permission_level' => 'employee', 'perm_keys' => []],
                    13 => ['permission_level' => 'admin', 'perm_keys' => ['formDesignerMaintain']],
                    default => ['permission_level' => 'admin', 'perm_keys' => ['survey']],
                });
            }

            return Http::response([], 404);
        });
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        return [
            'title' => '测试问卷',
            'description' => '描述',
            'theme' => ['color' => '#ff0000'],
            'questions' => [
                ['id' => 'q1', 'type' => 'radio', 'title' => '是否满意', 'required' => true,
                    'options' => [['id' => 'yes', 'label' => '满意'], ['id' => 'no', 'label' => '不满意'], ['id' => 'other', 'label' => '其他', 'allowInput' => true]],
                    'logic' => ['jumps' => [['optionId' => 'yes', 'to' => 'q4']]]],
                ['id' => 'q2', 'type' => 'textarea', 'title' => '为什么不满意', 'required' => true],
                ['id' => 'q3', 'type' => 'checkbox', 'title' => '哪些方面', 'required' => false, 'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']], 'props' => ['max' => 1]],
                ['id' => 'pb', 'type' => 'pagebreak'],
                ['id' => 'q4', 'type' => 'nps', 'title' => '推荐度', 'required' => true],
                ['id' => 'q5', 'type' => 'text', 'title' => '手机号', 'required' => false, 'props' => ['format' => 'phone']],
                ['id' => 'q6', 'type' => 'matrix_radio', 'title' => '矩阵', 'required' => false, 'rows' => [['id' => 'r1', 'label' => '行1'], ['id' => 'r2', 'label' => '行2']], 'options' => [['id' => 'c1', 'label' => '列1'], ['id' => 'c2', 'label' => '列2']]],
                ['id' => 'q7', 'type' => 'file', 'title' => '附件', 'required' => false, 'props' => ['maxCount' => 2, 'accept' => 'image']],
                ['id' => 'q8', 'type' => 'contact', 'title' => '联系方式', 'required' => false, 'props' => ['fields' => ['name', 'phone']], 'logic' => ['show' => ['qid' => 'q1', 'values' => ['no']]]],
            ],
            'ending' => ['message' => '谢谢'],
        ];
    }

    private function createPublished(array $headers = self::MEMBER, array $settings = []): Survey
    {
        $res = $this->withHeaders($headers)->postJson('/api/v1/survey/surveys', ['schema' => $this->schema(), 'settings' => $settings]);
        $res->assertCreated();
        $id = $res->json('data.id');
        $this->withHeaders($headers)->postJson("/api/v1/survey/surveys/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'published');

        return Survey::query()->findOrFail($id);
    }

    public function test_create_normalizes_and_requires_publish_before_fill(): void
    {
        $res = $this->withHeaders(self::MEMBER)->postJson('/api/v1/survey/surveys', ['schema' => $this->schema()]);
        $res->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.title', '测试问卷')
            ->assertJsonPath('data.question_count', 8)
            ->assertJsonPath('data.theme_color', '#ff0000')
            ->assertJsonPath('data.owner_name', '小明');
        $code = $res->json('data.code');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{6}$/', $code);
        $this->assertSame("http://s.test/s/{$code}", $res->json('data.share_url'));
        // 跳题 / 显示逻辑保留
        $this->assertSame([['optionId' => 'yes', 'to' => 'q4']], $res->json('data.schema.questions.0.logic.jumps'));
        $this->assertSame(['qid' => 'q1', 'values' => ['no']], $res->json('data.schema.questions.8.logic.show'));

        // 未发布：公开接口能看到标题但不开放
        $this->getJson("/api/v1/survey-public/{$code}")->assertOk()
            ->assertJsonPath('data.state.open', false)->assertJsonPath('data.state.reason', 'draft')
            ->assertJsonMissingPath('data.survey.questions');
        $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => []])->assertStatus(409);
    }

    public function test_publish_requires_questions_and_snapshots_schema(): void
    {
        $res = $this->withHeaders(self::MEMBER)->postJson('/api/v1/survey/surveys', ['title' => '空问卷']);
        $id = $res->json('data.id');
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$id}/publish")->assertStatus(422);

        $survey = $this->createPublished();
        $this->assertSame(1, $survey->published_version);
        // 改草稿不影响发布版
        $schema = $this->schema();
        $schema['title'] = '改名了';
        $this->withHeaders(self::MEMBER)->putJson("/api/v1/survey/surveys/{$survey->id}", ['schema' => $schema])->assertOk()
            ->assertJsonPath('data.has_unpublished_changes', true)->assertJsonPath('data.title', '改名了');
        $this->getJson("/api/v1/survey-public/{$survey->code}")->assertJsonPath('data.survey.title', '测试问卷');
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$survey->id}/publish")->assertJsonPath('data.published_version', 2);
        $this->getJson("/api/v1/survey-public/{$survey->code}")->assertJsonPath('data.survey.title', '改名了')->assertJsonPath('data.survey.version', 2);
    }

    public function test_anonymous_submit_with_logic_replay_and_validation(): void
    {
        $survey = $this->createPublished();
        $code = $survey->code;

        $this->getJson("/api/v1/survey-public/{$code}")->assertOk()
            ->assertJsonPath('data.state.open', true)
            ->assertJsonPath('data.survey.requires_login', false)
            ->assertJsonCount(9, 'data.survey.questions');

        // 缺必答 → 422，错误按题 id
        $r = $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'no'], 'device_id' => 'device-0001']);
        $r->assertStatus(422);
        $this->assertArrayHasKey('q2', $r->json('errors'));
        $this->assertArrayHasKey('q4', $r->json('errors'));

        // 多选超限 / 手机格式
        $r = $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'no', 'q2' => 'x', 'q3' => ['a', 'b'], 'q4' => 5, 'q5' => '123'], 'device_id' => 'device-0001']);
        $r->assertStatus(422);
        $this->assertSame('最多选择 1 项', $r->json('errors.q3.0'));
        $this->assertSame('手机号格式不正确', $r->json('errors.q5.0'));

        // q1=yes 跳到 q4：q2 必答被跳过不报错，q2 / q3 的答案丢弃；q8 显示逻辑不满足也丢弃
        $r = $this->postJson("/api/v1/survey-public/{$code}/responses", [
            'answers' => ['q1' => 'yes', 'q2' => '应被丢弃', 'q3' => ['a'], 'q4' => 9, 'q5' => '13800000000', 'q6' => ['r1' => 'c2'], 'q8' => ['name' => '丢弃']],
            'device_id' => 'device-0001', 'duration_sec' => 42,
        ]);
        $r->assertCreated()->assertJsonPath('data.ending.message', '谢谢');
        $resp = SurveyResponse::query()->first();
        $this->assertSame(['q1' => 'yes', 'q4' => 9, 'q5' => '13800000000', 'q6' => ['r1' => 'c2']], $resp->answers);
        $this->assertSame(42, $resp->duration_sec);
        $this->assertSame(1, $survey->fresh()->response_count);

        // 「其他」填写内容
        $r = $this->postJson("/api/v1/survey-public/{$code}/responses", [
            'answers' => ['q1' => 'other', 'q2' => '一般般', 'q4' => 3, 'q8' => ['name' => '李四', 'phone' => '13900000000']],
            'others' => ['q1' => ['other' => '说不上来']],
            'device_id' => 'device-0002',
        ]);
        $r->assertCreated();
        $second = SurveyResponse::query()->orderByDesc('id')->first();
        $this->assertSame(['q1' => ['other' => '说不上来']], $second->others);
        $this->assertArrayNotHasKey('q8', $second->answers, 'q1 != no 时 q8 隐藏');
    }

    public function test_limit_per_device_and_max_responses(): void
    {
        $survey = $this->createPublished(self::MEMBER, ['limit_per' => 'device', 'max_responses' => 2]);
        $code = $survey->code;
        $good = ['answers' => ['q1' => 'yes', 'q4' => 10]];

        $this->postJson("/api/v1/survey-public/{$code}/responses", $good + ['device_id' => 'dev-aaaaaaaa'])->assertCreated();
        $this->postJson("/api/v1/survey-public/{$code}/responses", $good + ['device_id' => 'dev-aaaaaaaa'])->assertStatus(409);
        $this->getJson("/api/v1/survey-public/{$code}?device_id=dev-aaaaaaaa")->assertJsonPath('data.state.reason', 'already');
        $this->postJson("/api/v1/survey-public/{$code}/responses", $good + ['device_id' => 'dev-bbbbbbbb'])->assertCreated();
        // 满额
        $this->postJson("/api/v1/survey-public/{$code}/responses", $good + ['device_id' => 'dev-cccccccc'])->assertStatus(409);
        $this->getJson("/api/v1/survey-public/{$code}")->assertJsonPath('data.state.reason', 'full');
    }

    public function test_time_window_and_pause_end(): void
    {
        $survey = $this->createPublished(self::MEMBER, ['start_at' => now()->addDay()->toDateTimeString()]);
        $this->getJson("/api/v1/survey-public/{$survey->code}")->assertJsonPath('data.state.reason', 'not_started');

        $this->withHeaders(self::MEMBER)->putJson("/api/v1/survey/surveys/{$survey->id}", ['settings' => ['end_at' => now()->subMinute()->toDateTimeString()]])->assertOk();
        $this->getJson("/api/v1/survey-public/{$survey->code}")->assertJsonPath('data.state.reason', 'ended');

        $this->withHeaders(self::MEMBER)->putJson("/api/v1/survey/surveys/{$survey->id}", ['settings' => []])->assertOk();
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$survey->id}/pause")->assertJsonPath('data.status', 'paused');
        $this->getJson("/api/v1/survey-public/{$survey->code}")->assertJsonPath('data.state.reason', 'paused');
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$survey->id}/resume")->assertJsonPath('data.status', 'published');
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$survey->id}/end")->assertJsonPath('data.status', 'ended');
        $this->getJson("/api/v1/survey-public/{$survey->code}")->assertJsonPath('data.state.reason', 'ended');
        $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$survey->id}/pause")->assertStatus(422);
    }

    public function test_login_required_survey(): void
    {
        $survey = $this->createPublished(self::MEMBER, ['access' => 'login', 'limit_per' => 'user']);
        $code = $survey->code;

        // 公开接口：只给元信息，不给题
        $this->getJson("/api/v1/survey-public/{$code}")->assertOk()
            ->assertJsonPath('data.state.need_login', true)->assertJsonPath('data.survey.requires_login', true)
            ->assertJsonMissingPath('data.survey.questions');
        $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'yes', 'q4' => 1]])->assertStatus(401);

        // 别的企业的登录用户 → 403
        $this->withHeaders(self::OTHER_COMPANY)->getJson("/api/v1/survey/fill/{$code}")->assertStatus(403);

        // 本企业成员 → 能看题、能交，第二次 409
        $this->withHeaders(self::ADMIN)->getJson("/api/v1/survey/fill/{$code}")->assertOk()
            ->assertJsonPath('data.state.open', true)->assertJsonPath('data.me.user_id', 10)->assertJsonCount(9, 'data.survey.questions');
        $this->withHeaders(self::ADMIN)->postJson("/api/v1/survey/fill/{$code}/responses", ['answers' => ['q1' => 'yes', 'q4' => 8]])->assertCreated();
        $this->withHeaders(self::ADMIN)->postJson("/api/v1/survey/fill/{$code}/responses", ['answers' => ['q1' => 'yes', 'q4' => 8]])->assertStatus(409);
        $this->assertSame('admin', SurveyResponse::query()->first()->user_name);
    }

    public function test_file_upload_and_download(): void
    {
        $survey = $this->createPublished();
        $code = $survey->code;

        $this->post("/api/v1/survey-public/{$code}/files", ['question_id' => 'q2', 'file' => UploadedFile::fake()->image('a.png')])->assertStatus(422);
        $this->post("/api/v1/survey-public/{$code}/files", ['question_id' => 'q7', 'file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertStatus(422);
        $up = $this->post("/api/v1/survey-public/{$code}/files", ['question_id' => 'q7', 'file' => UploadedFile::fake()->image('shot.png', 10, 10)]);
        $up->assertCreated();
        $fid = $up->json('data.file_id');
        Storage::disk('local')->assertExists(SurveyFile::query()->first()->path);

        // 用不存在的 file_id 提交 → 422；用正确的 → 附件回填 response_id
        $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'yes', 'q4' => 7, 'q7' => ['nope']]])->assertStatus(422);
        $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'yes', 'q4' => 7, 'q7' => [$fid]]])->assertCreated();
        $file = SurveyFile::query()->first();
        $this->assertNotNull($file->response_id);
        // 同一个附件不能再用
        $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'yes', 'q4' => 7, 'q7' => [$fid]]])->assertStatus(422);

        // 管理端下载：问卷主人能下，别的企业 404
        // 默认按附件下载、不让浏览器猜类型；位图带 inline=1 才内联（审计 Z-159）
        $this->withHeaders(self::MEMBER)->get("/api/v1/survey/files/{$fid}")->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
        $inline = $this->withHeaders(self::MEMBER)->get("/api/v1/survey/files/{$fid}?inline=1")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringStartsWith('inline', (string) $inline->headers->get('Content-Disposition'));
        $this->withHeaders(self::OTHER_COMPANY)->get("/api/v1/survey/files/{$fid}")->assertNotFound();
    }

    public function test_permissions_member_vs_admin_and_cross_company(): void
    {
        $survey = $this->createPublished(self::MEMBER);
        $other = $this->createPublished(self::ADMIN);

        // 勾了问卷管理的管理员看到全部，也能只看自己的
        $this->withHeaders(self::ADMIN)->getJson('/api/v1/survey/surveys')->assertJsonPath('meta.total', 2);
        $this->withHeaders(self::ADMIN)->getJson('/api/v1/survey/surveys?scope=mine')->assertJsonPath('meta.total', 1);
        $this->withHeaders(self::ADMIN)->getJson('/api/v1/survey/me')->assertJsonPath('data.can_manage_all', true)->assertJsonPath('data.can_manage', true)->assertJsonPath('data.level', 'admin');
        $this->withHeaders(self::ADMIN)->getJson("/api/v1/survey/surveys/{$survey->id}")->assertOk()->assertJsonPath('data.can_manage', true);

        // R1：普通员工、没勾问卷管理的管理员：管理端一律 403（列表、详情、统计、答卷、模板、新建），/me 说不能管
        foreach ([self::EMPLOYEE, self::ADMIN_NO_SURVEY] as $who) {
            $this->withHeaders($who)->getJson('/api/v1/survey/me')->assertOk()->assertJsonPath('data.can_manage', false);
            $this->withHeaders($who)->getJson('/api/v1/survey/surveys')->assertStatus(403)->assertJsonPath('code', 'SURVEY_FORBIDDEN');
            $this->withHeaders($who)->getJson("/api/v1/survey/surveys/{$survey->id}")->assertStatus(403);
            $this->withHeaders($who)->getJson("/api/v1/survey/surveys/{$survey->id}/stats")->assertStatus(403);
            $this->withHeaders($who)->getJson("/api/v1/survey/surveys/{$survey->id}/responses")->assertStatus(403);
            $this->withHeaders($who)->getJson('/api/v1/survey/templates')->assertStatus(403);
            $this->withHeaders($who)->postJson('/api/v1/survey/surveys', ['title' => 'x'])->assertStatus(403);
            $this->withHeaders($who)->deleteJson("/api/v1/survey/surveys/{$survey->id}")->assertStatus(403);
            // 填写不受影响
            $this->withHeaders($who)->getJson("/api/v1/survey/fill/{$survey->code}")->assertOk();
        }
        $this->assertNotNull(\App\Models\Survey::query()->find($survey->id));
        // 跨企业 404
        $this->withHeaders(self::OTHER_COMPANY)->getJson("/api/v1/survey/surveys/{$survey->id}")->assertNotFound();
        $this->withHeaders(self::OTHER_COMPANY)->getJson("/api/v1/survey/surveys/{$survey->id}/stats")->assertNotFound();
        // 没有上下文 → 401（withHeaders 会留在默认头里，先清掉）
        $this->flushHeaders()->getJson('/api/v1/survey/surveys')->assertStatus(401);
    }

    public function test_copy_delete_and_qrcode(): void
    {
        $survey = $this->createPublished();
        $copy = $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$survey->id}/copy");
        $copy->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.title', '测试问卷（副本）');
        $this->assertNotSame($survey->code, $copy->json('data.code'));

        $png = $this->withHeaders(self::MEMBER)->get("/api/v1/survey/surveys/{$survey->id}/qrcode?size=240");
        $png->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame("\x89PNG", substr($png->getContent(), 0, 4));

        $this->withHeaders(self::MEMBER)->deleteJson("/api/v1/survey/surveys/{$survey->id}")->assertOk();
        $this->getJson("/api/v1/survey-public/{$survey->code}")->assertNotFound();
        $this->withHeaders(self::MEMBER)->getJson('/api/v1/survey/surveys')->assertJsonPath('meta.total', 1);
    }

    public function test_stats_responses_and_export(): void
    {
        $survey = $this->createPublished();
        $code = $survey->code;
        $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'yes', 'q4' => 10, 'q6' => ['r1' => 'c1', 'r2' => 'c2']], 'duration_sec' => 30])->assertCreated();
        $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'no', 'q2' => '太贵了', 'q3' => ['b'], 'q4' => 2, 'q6' => ['r1' => 'c1'], 'q8' => ['name' => '王五', 'phone' => '13700000000']], 'duration_sec' => 90])->assertCreated();
        $this->postJson("/api/v1/survey-public/{$code}/responses", ['answers' => ['q1' => 'yes', 'q4' => 8]])->assertCreated();

        $stats = $this->withHeaders(self::MEMBER)->getJson("/api/v1/survey/surveys/{$survey->id}/stats?fresh=1");
        $stats->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.avg_duration_sec', 60)
            ->assertJsonPath('data.questions.0.options.0.count', 2)
            ->assertJsonPath('data.questions.0.options.0.percent', 66.7)
            ->assertJsonPath('data.questions.1.answered', 1)
            ->assertJsonPath('data.questions.1.samples.0.text', '太贵了');
        $nps = collect($stats->json('data.questions'))->firstWhere('id', 'q4');
        $this->assertSame(3, $nps['answered']);
        $this->assertSame(1, $nps['nps']['promoters']);
        $this->assertSame(1, $nps['nps']['detractors']);
        $this->assertSame(0, $nps['nps']['score']);
        $matrix = collect($stats->json('data.questions'))->firstWhere('id', 'q6');
        $this->assertSame(2, $matrix['rows'][0]['cells'][0]['count']);
        $this->assertSame(100.0, (float) $matrix['rows'][0]['cells'][0]['percent']);
        $this->assertCount(30, $stats->json('data.trend'));

        $list = $this->withHeaders(self::MEMBER)->getJson("/api/v1/survey/surveys/{$survey->id}/responses?page_size=2");
        $list->assertOk()->assertJsonPath('meta.total', 3)->assertJsonCount(2, 'data')->assertJsonCount(8, 'questions');
        $this->assertSame('满意', $list->json('data.0.texts.q1'));
        $rid = $list->json('data.1.id');
        $this->withHeaders(self::MEMBER)->getJson("/api/v1/survey/surveys/{$survey->id}/responses/{$rid}")->assertOk()
            ->assertJsonPath('data.texts.q6', '行1：列1')->assertJsonPath('data.texts.q8', '姓名：王五；手机：13700000000');
        $first = $list->json('data.0.id') - 2;
        $this->withHeaders(self::MEMBER)->getJson("/api/v1/survey/surveys/{$survey->id}/responses/{$first}")->assertJsonPath('data.texts.q6', '行1：列1；行2：列2');
        $this->withHeaders(self::MEMBER)->getJson("/api/v1/survey/surveys/{$survey->id}/responses?keyword=太贵")->assertJsonPath('meta.total', 1);

        $xlsx = $this->withHeaders(self::MEMBER)->get("/api/v1/survey/surveys/{$survey->id}/responses/export");
        $xlsx->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $xlsx->headers->get('Content-Type'));
        $tmp = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($tmp, $xlsx->getFile()->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('太贵了', $sheet);
        $this->assertStringContainsString('1. 是否满意', $sheet);
        $zip->close();
        unlink($tmp);

        $this->withHeaders(self::MEMBER)->deleteJson("/api/v1/survey/surveys/{$survey->id}/responses/{$rid}")->assertOk();
        $this->assertSame(2, $survey->fresh()->response_count);
    }

    public function test_templates_seed_use_and_save(): void
    {
        $this->seed(TemplateSeeder::class);
        $this->seed(TemplateSeeder::class); // 幂等
        $list = $this->withHeaders(self::MEMBER)->getJson('/api/v1/survey/templates');
        $list->assertOk()->assertJsonCount(7, 'data')->assertJsonPath('data.0.builtin', true);
        $tid = $list->json('data.0.id');
        $this->withHeaders(self::MEMBER)->getJson("/api/v1/survey/templates/{$tid}")->assertOk()->assertJsonStructure(['data' => ['schema' => ['questions'], 'settings']]);

        $created = $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/templates/{$tid}/use", ['title' => '我的满意度']);
        $created->assertCreated()->assertJsonPath('data.title', '我的满意度')->assertJsonPath('data.status', 'draft');
        $sid = $created->json('data.id');
        // 模板里的跳题 / 显示逻辑经过 normalize 仍然成立（product 模板 q4→q7）
        $product = collect($list->json('data'))->firstWhere('name', '产品使用反馈');
        $detail = $this->withHeaders(self::MEMBER)->getJson("/api/v1/survey/templates/{$product['id']}");
        $q4 = collect($detail->json('data.schema.questions'))->firstWhere('id', 'q4');
        $this->assertSame([['optionId' => 'o2', 'to' => 'q7']], $q4['logic']['jumps']);

        $saved = $this->withHeaders(self::MEMBER)->postJson("/api/v1/survey/surveys/{$sid}/save-as-template", ['name' => '企业模板A']);
        $saved->assertCreated()->assertJsonPath('data.builtin', false)->assertJsonPath('data.can_delete', true);
        $this->withHeaders(self::MEMBER)->getJson('/api/v1/survey/templates')->assertJsonCount(8, 'data');
        $this->withHeaders(self::OTHER_COMPANY)->getJson('/api/v1/survey/templates')->assertJsonCount(7, 'data');
        $this->withHeaders(self::MEMBER)->deleteJson("/api/v1/survey/templates/{$tid}")->assertStatus(403);
        $this->withHeaders(self::MEMBER)->deleteJson("/api/v1/survey/templates/{$saved->json('data.id')}")->assertOk();
    }

    public function test_schema_normalizer_drops_dangling_logic(): void
    {
        $schema = $this->schema();
        $schema['questions'][0]['logic']['jumps'][] = ['optionId' => 'no', 'to' => 'nonexistent'];
        $schema['questions'][0]['logic']['jumps'][] = ['optionId' => 'ghost', 'to' => 'q4'];
        $schema['questions'][8]['logic']['show'] = ['qid' => 'q9_missing', 'values' => ['x']];
        $schema['questions'][] = ['id' => 'q1', 'type' => 'text', 'title' => '重复 id'];
        $this->withHeaders(self::MEMBER)->postJson('/api/v1/survey/surveys', ['schema' => $schema])->assertStatus(422);
        array_pop($schema['questions']);
        $res = $this->withHeaders(self::MEMBER)->postJson('/api/v1/survey/surveys', ['schema' => $schema]);
        $res->assertCreated();
        $this->assertSame([['optionId' => 'yes', 'to' => 'q4']], $res->json('data.schema.questions.0.logic.jumps'));
        $this->assertNull($res->json('data.schema.questions.8.logic.show'));
        $this->withHeaders(self::MEMBER)->postJson('/api/v1/survey/surveys', ['schema' => ['questions' => [['type' => 'bogus']]]])->assertStatus(422);
    }
}
