<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

class ClarifyStageTest extends TestCase
{
    use RefreshDatabase;

    private const APP_NAME = 'Sales Management';

    private const Q_TITLE = 'Which stages does your sales process have?';

    private const OPT_LEAD = 'Lead';

    private const OPT_QUOTE = 'Quote';

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function clarify(): ClarifyService
    {
        return $this->app->make(ClarifyService::class);
    }

    private function newSession(): AiGenSession
    {
        return $this->app->make(SessionService::class)->create(7, 42, 'A sales system for customers and deals');
    }

    private function blueprintOf(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    /** A structurally complete model output. */
    private function goodPayload(array $overrides = []): array
    {
        return $overrides + [
            'domain' => 'crm',
            'app' => ['name' => self::APP_NAME],
            'summary' => 'Manage customers, deals and contracts',
            'modules' => [
                ['key' => 'customer', 'name' => 'Customers', 'recommended' => true],
                ['key' => 'contact', 'name' => 'Contacts', 'recommended' => true],
                ['key' => 'opportunity', 'name' => 'Deals', 'recommended' => true, 'needsApproval' => false],
                ['key' => 'contract', 'name' => 'Contracts', 'recommended' => true, 'needsApproval' => true, 'needsPrint' => true],
                ['key' => 'aftersale', 'name' => 'Service tickets', 'recommended' => false],
            ],
            'questions' => [
                [
                    'key' => 'sales_process',
                    'title' => self::Q_TITLE,
                    'type' => 'multiple',
                    'required' => true,
                    'options' => [
                        ['key' => 'lead', 'label' => self::OPT_LEAD],
                        ['key' => 'opportunity', 'label' => 'Deal'],
                        ['key' => 'quote', 'label' => self::OPT_QUOTE],
                    ],
                ],
                [
                    'key' => 'contract_approval',
                    'title' => 'How many approval levels do contracts need?',
                    'type' => 'single',
                    'required' => false,
                    'options' => [
                        ['key' => 'one', 'label' => 'One'],
                        ['key' => 'two', 'label' => 'Two'],
                    ],
                ],
            ],
        ];
    }

    /** @return array<int, string> issue codes carried by a rejected human submission */
    private function issueCodes(BlueprintValidationException $e): array
    {
        return array_column($e->validation->toArray()['issues'], 'code');
    }

    public function test_generation_stores_modules_and_questions_awaiting_confirmation(): void
    {
        $this->deepseek->pushJson($this->goodPayload(), 1234);

        $session = $this->newSession();
        $record = $this->clarify()->generate($session);

        $session->refresh();

        $this->assertSame(Stage::Clarify, $session->stage);
        $this->assertSame(SessionStatus::AwaitingConfirmation, $session->status);
        $this->assertSame('crm', $session->domain);
        $this->assertSame(1234, $session->token_usage['total_tokens']);

        $blueprint = $this->blueprintOf($session);

        $this->assertSame(self::APP_NAME, $blueprint->appName());
        $this->assertCount(5, $blueprint->modules());
        $this->assertCount(2, $blueprint->questions());
        $this->assertFalse((bool) $record->confirmed, 'an AI-generated version must never count as confirmed');

        // recommended modules are pre-ticked so the user can click straight through
        $this->assertSame(
            ['customer', 'contact', 'opportunity', 'contract'],
            $blueprint->selectedModuleKeys(),
        );
    }

    public function test_generation_sanitises_module_keys_and_dedupes(): void
    {
        $this->deepseek->pushJson($this->goodPayload([
            'modules' => [
                ['key' => 'Customer Management', 'name' => 'Customers'],
                ['key' => 'customer_management', 'name' => 'Customers again'],
                ['key' => 'customerManagement', 'name' => 'Customers once more'],
                ['key' => '', 'name' => 'Module with no key'],
            ],
        ]));

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $keys = array_column($this->blueprintOf($session)->modules(), 'key');

        $this->assertCount(4, $keys);
        $this->assertSame($keys, array_unique($keys), 'module keys must be unique or downstream references cross over');

        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $key);
        }
    }

    public function test_questions_with_too_few_options_are_dropped_not_repaired(): void
    {
        $this->deepseek->pushJson($this->goodPayload([
            'questions' => [
                ['key' => 'ok', 'title' => 'Has two options', 'options' => [
                    ['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => 'B'],
                ]],
                ['key' => 'bad', 'title' => 'Has one option', 'options' => [['key' => 'a', 'label' => 'A']]],
            ],
        ]));

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $questions = $this->blueprintOf($session)->questions();

        $this->assertCount(1, $questions);
        $this->assertSame('ok', $questions[0]['key']);
        // losing one question is not worth another round trip, so only one call was made
        $this->assertCount(1, $this->deepseek->calls);
    }

    public function test_too_few_modules_triggers_a_repair_round(): void
    {
        $this->deepseek
            ->pushJson($this->goodPayload(['modules' => [['key' => 'customer', 'name' => 'Customers']]]))
            ->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $this->assertCount(2, $this->deepseek->calls);

        // the repair instruction must point at the offending path, or the model cannot act on it
        $this->assertStringContainsString('[modules]', (string) $this->deepseek->lastRepairInstruction());

        $this->assertCount(5, $this->blueprintOf($session)->modules());
    }

    /** 用户说了「只要两张表」，模型给两个模块是对的，不该再花一次调用逼它凑数 */
    public function test_a_deliberately_small_system_is_not_sent_back_for_more_modules(): void
    {
        $this->deepseek->pushJson($this->goodPayload(['modules' => [
            ['key' => 'device', 'name' => '设备台账'], ['key' => 'repair', 'name' => '维修记录'],
        ]]));
        $session = $this->newSession();
        $session->update(['intent_text' => '按附件做一套小型设备台账系统，只要两张表：设备台账、维修记录。']);

        $this->clarify()->generate($session);

        $this->assertCount(1, $this->deepseek->calls);
        $this->assertCount(2, $this->blueprintOf($session)->modules());
    }

    public function test_non_json_output_is_repaired(): void
    {
        $this->deepseek
            ->pushRaw('Sure! Here is the plan you asked for:')
            ->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $this->assertCount(2, $this->deepseek->calls);
        $this->assertSame(SessionStatus::AwaitingConfirmation, $session->refresh()->status);
    }

    public function test_exhausted_repair_rounds_marks_the_session_failed(): void
    {
        config(['deepseek.max_repair_rounds' => 1]);

        $this->deepseek->pushRaw('not json')->pushRaw('still not json');

        $session = $this->newSession();

        try {
            $this->clarify()->generate($session);
            $this->fail('GenerationFailedException expected');
        } catch (GenerationFailedException $e) {
            $this->assertSame(Stage::Clarify, $e->stage);
        }

        $session->refresh();

        $this->assertSame(SessionStatus::Failed, $session->status);
        $this->assertNotNull($session->last_error);
    }

    // ---------- human selection ----------

    public function test_submitting_answers_confirms_and_advances_to_outline(): void
    {
        $this->deepseek->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $this->clarify()->submitAnswers(
            $session,
            ['customer', 'opportunity'],
            ['sales_process' => ['lead', 'quote'], 'contract_approval' => 'two'],
            true,
            42,
        );

        $session->refresh();

        $this->assertSame(Stage::Outline, $session->stage);
        $this->assertSame(SessionStatus::Active, $session->status);

        $blueprint = $this->blueprintOf($session);

        $this->assertSame(['customer', 'opportunity'], $blueprint->selectedModuleKeys());
        // single-choice answers are stored as arrays too, so downstream handles one shape
        $this->assertSame(['two'], $blueprint->answers()['contract_approval']);
        $this->assertSame(['lead', 'quote'], $blueprint->answers()['sales_process']);
    }

    public function test_submitting_answers_without_confirm_keeps_the_stage(): void
    {
        $this->deepseek->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $this->clarify()->submitAnswers($session, ['customer'], ['sales_process' => ['lead']], false, 42);

        $this->assertSame(Stage::Clarify, $session->refresh()->stage);
    }

    public function test_required_question_must_be_answered(): void
    {
        $this->deepseek->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        try {
            // sales_process is required and deliberately left unanswered
            $this->clarify()->submitAnswers($session, ['customer'], ['contract_approval' => 'one']);
            $this->fail('a missing required answer should be rejected');
        } catch (BlueprintValidationException $e) {
            $this->assertContains('clarify.answer_required', $this->issueCodes($e));
        }
    }

    public function test_unknown_module_key_is_rejected(): void
    {
        $this->deepseek->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        try {
            $this->clarify()->submitAnswers($session, ['not_a_module'], ['sales_process' => ['lead']]);
            $this->fail('an unknown module key should be rejected');
        } catch (BlueprintValidationException $e) {
            $this->assertContains('clarify.unknown_module', $this->issueCodes($e));
        }
    }

    /**
     * single 只是「通常只选一项」的提示，不再拦人：客户说「先合同后打款」和
     * 「先打款后合同」都有，那就是都有。
     */
    public function test_single_choice_question_accepts_multiple_values(): void
    {
        $this->deepseek->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $this->clarify()->submitAnswers($session, ['customer'], [
            'sales_process' => ['lead'],
            'contract_approval' => ['one', 'two'],
        ], false, 42);

        $this->assertSame(['one', 'two'], $this->blueprintOf($session)->answers()['contract_approval']);
    }

    public function test_custom_answers_are_kept_trimmed_and_digested(): void
    {
        $this->deepseek->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $long = str_repeat('很长', 80);

        $this->clarify()->submitAnswers($session, ['customer'], [
            'sales_process' => ['lead', 'custom:  先付 30% 定金再签合同  '],
            'contract_approval' => ['custom:'.$long],
        ], false, 42);

        $blueprint = $this->blueprintOf($session);
        $answers = $blueprint->answers();

        $this->assertSame(['lead', 'custom:先付 30% 定金再签合同'], $answers['sales_process']);
        $this->assertSame(100, mb_strlen(mb_substr($answers['contract_approval'][0], mb_strlen('custom:'))), '自填答案截到 100 字');

        $digest = ClarifyService::answerDigest($blueprint);
        $byQuestion = array_column($digest, 'answer', 'question');
        $first = $byQuestion[array_key_first($byQuestion)];
        $this->assertContains('自填：先付 30% 定金再签合同', $first, '自填答案要进下游提示词');

        // 只填了空白的自填答案等于没答
        try {
            $this->clarify()->submitAnswers($session, ['customer'], [
                'sales_process' => ['custom:   '],
                'contract_approval' => ['one'],
            ], false, 42);
            $this->fail('空白自填答案不该通过必填校验');
        } catch (BlueprintValidationException $e) {
            $this->assertContains('clarify.answer_required', $this->issueCodes($e));
        }
    }

    public function test_answers_outside_the_option_list_are_discarded(): void
    {
        $this->deepseek->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);

        $this->clarify()->submitAnswers($session, ['customer'], [
            'sales_process' => ['lead', 'invented_option'],
            'not_a_question' => ['whatever'],
        ], false, 42);

        $answers = $this->blueprintOf($session)->answers();

        $this->assertSame(['lead'], $answers['sales_process']);
        $this->assertArrayNotHasKey('not_a_question', $answers);
    }

    public function test_regenerating_clears_stale_answers(): void
    {
        $this->deepseek->pushJson($this->goodPayload())->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);
        $this->clarify()->submitAnswers($session, ['customer'], ['sales_process' => ['lead']], false, 42);

        $this->assertNotSame([], $this->blueprintOf($session)->answers());

        // after a fresh questionnaire the old option keys may no longer exist
        $this->clarify()->generate($session->refresh());

        $this->assertSame([], $this->blueprintOf($session)->answers());
    }

    public function test_answer_digest_pairs_questions_with_chosen_labels(): void
    {
        $this->deepseek->pushJson($this->goodPayload());

        $session = $this->newSession();
        $this->clarify()->generate($session);
        $this->clarify()->submitAnswers($session, ['customer'], [
            'sales_process' => ['lead', 'quote'],
        ], false, 42);

        $digest = ClarifyService::answerDigest($this->blueprintOf($session));

        $this->assertSame([
            ['question' => self::Q_TITLE, 'answer' => [self::OPT_LEAD, self::OPT_QUOTE]],
        ], $digest);
    }
}
