<?php

namespace App\Http\Controllers;

use App\Acl\CompanyProbe;
use App\Billing\ToolPointsEstimate;
use App\Billing\UsageContext;
use App\FormulaAssist\AssistException;
use App\FormulaAssist\Clarify;
use App\FormulaAssist\FieldBook;
use App\FormulaAssist\FormulaAssist;
use App\FormulaAssist\ModelWriter;
use App\Http\Middleware\PlanGate;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Tools\Access\ExternalAiConsent;
use App\Tools\Runtime\ToolException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * 表单设计器「用一句话设置」（product/54 第二节）。
 *
 *   POST /formula-assist/parse  固定规则，不调模型、不扣点
 *   POST /formula-assist/ask    调模型，扣「问答」的点；没给出能用的公式不扣
 *
 * 两个都要能设计表单（超管，或勾了表单设计权限的管理员）。接口不读也不写任何表单：
 * 字段清单由设计器带上来（可能还没保存），公式也只是还回去，由用户点「用这个」。
 * 日志里不记句子和字段名。
 */
class FormulaAssistController extends Controller
{
    public function __construct(
        private readonly FormulaAssist $assist,
        private readonly ModelWriter $model,
        private readonly CompanyProbe $probe,
        private readonly ExternalAiConsent $consent,
        private readonly UsageContext $usage,
    ) {}

    public function parse(Request $request): JsonResponse
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        $key = 'formula-assist:parse:'.$this->who($request);
        if (RateLimiter::tooManyAttempts($key, (int) config('formula_assist.parse_per_minute', 60))) {
            return $this->fail('AI_RATE_LIMITED', '点得太快了，请过一会儿再试。', 429);
        }
        RateLimiter::hit($key, 60);
        [$book, $sentence] = $this->input($request);
        try {
            $out = $this->assist->byRules($book, $sentence);
        } catch (Clarify $e) {
            return $this->clarify($e);
        } catch (AssistException $e) {
            return $this->clarify(new Clarify($e->getMessage().'。'));
        }
        if ($out !== null) {
            return response()->json(['data' => ['status' => 'ok'] + $out]);
        }

        return response()->json(['data' => ['status' => 'need_ai', 'ai' => $this->offer($request, $book, $sentence)]]);
    }

    public function ask(Request $request): JsonResponse
    {
        if (($no = $this->denied($request)) !== null) {
            return $no;
        }
        [$book, $sentence] = $this->input($request);
        try {
            $this->consent->assertDraftAllowed((int) $request->headers->get('X-Company-Id', 0), false, (string) config('tools.vision.main_provider', ''));
        } catch (ToolException $e) {
            return response()->json($e->toResponse(), $e->status);
        }
        if (! $this->model->available()) {
            return $this->fail('AI_UNAVAILABLE', 'AI 服务还没有配置好，暂时用不了。', 503);
        }
        // 没给出公式不收点，所以要限次数，免得有人拿它白聊
        $miss = 'formula-assist:miss:'.$this->who($request);
        if (RateLimiter::tooManyAttempts($miss, (int) config('formula_assist.free_misses_per_day', 30))) {
            return $this->fail('AI_RATE_LIMITED', '今天让 AI 试的次数太多了，请明天再试，或者直接写公式。', 429);
        }
        $this->usage->tag(UsageContext::SCENE_TOOL, 'formula_assist', null);
        try {
            return response()->json(['data' => ['status' => 'ok'] + $this->assist->byModel($book, $sentence)]);
        } catch (Clarify $e) {
            RateLimiter::hit($miss, 86400);
            $request->attributes->set(PlanGate::NO_CHARGE, true);

            return $this->clarify($e);
        } catch (AssistException $e) {
            RateLimiter::hit($miss, 86400);

            return $this->fail('FORMULA_NOT_USABLE', $e->getMessage().(str_ends_with($e->getMessage(), '。') ? '' : '。').'这次不扣点。', 422);
        } catch (DeepSeekException $e) {
            RateLimiter::hit($miss, 86400);
            Log::warning('formula_assist.model_failed', ['status' => $e->httpStatus, 'retryable' => $e->retryable]);

            return $this->fail('AI_UNAVAILABLE', 'AI 这会儿没有回应，请过一会儿再试。这次不扣点。', 503);
        }
    }

    /** 交给 AI 之前要告诉用户的：大约几点、能不能用 @return array<string, mixed> */
    private function offer(Request $request, FieldBook $book, string $sentence): array
    {
        $reason = '';
        if (! $this->model->available()) {
            $reason = 'AI 服务还没有配置好，暂时用不了。';
        } else {
            try {
                $this->consent->assertDraftAllowed((int) $request->headers->get('X-Company-Id', 0), false, (string) config('tools.vision.main_provider', ''));
            } catch (ToolException $e) {
                $reason = $e->getMessage();
            }
        }
        $points = ToolPointsEstimate::enabled() ? app(ToolPointsEstimate::class)->cost('ai_ask', 1, $this->model->chars($book, $sentence)) : null;

        return ['available' => $reason === '', 'reason' => $reason, 'points' => $points];
    }

    private function denied(Request $request): ?JsonResponse
    {
        if (! (bool) config('formula_assist.enabled', true)) {
            return $this->fail('FEATURE_OFF', '「用一句话设置」暂时关闭了，可以直接写公式。', 404);
        }
        $company = (int) $request->headers->get('X-Company-Id', 0);
        $user = (int) $request->headers->get('X-User-Id', 0);
        if ($company <= 0 || $user <= 0) {
            return $this->fail('MISSING_AUTH_CONTEXT', '登录信息不完整，请重新登录。', 401);
        }
        if ((bool) config('atomic.acl_enabled', true) && ! $this->probe->canBuildSystems($company, $user)) {
            return $this->fail('AI_FORBIDDEN', '只有能设计表单的人才能用这个功能。', 403);
        }

        return null;
    }

    /** @return array{0: FieldBook, 1: string} */
    private function input(Request $request): array
    {
        $field = static fn (string $p): array => [
            $p.'.label' => ['required', 'string', 'max:100'],
            $p.'.type' => ['required', 'string', 'max:40'],
            $p.'.group' => ['nullable', 'string', 'max:100'],
            $p.'.format' => ['nullable', 'string', 'max:40'],
            $p.'.options' => ['nullable', 'array', 'max:200'],
            $p.'.options.*' => ['array:label,value'],
            $p.'.options.*.label' => ['nullable', 'string', 'max:200'],
            $p.'.options.*.value' => ['nullable', 'string', 'max:200'],
        ];
        $data = $request->validate([
            'sentence' => ['required', 'string', 'max:'.(int) config('formula_assist.max_sentence', 200)],
            'target' => ['required', 'array'],
            'fields' => ['present', 'array', 'max:'.(int) config('formula_assist.max_fields', 400)],
            'fields.*' => ['array'],
        ] + $field('target') + $field('fields.*'), [
            'sentence.required' => '请先说一句话。',
            'sentence.max' => '这句话太长了，请控制在 '.(int) config('formula_assist.max_sentence', 200).' 个字以内。',
            'fields.max' => '这张表单的字段太多，暂时用不了，请直接写公式。',
        ]);

        return [new FieldBook($data['target'], array_values($data['fields'])), $data['sentence']];
    }

    private function clarify(Clarify $e): JsonResponse
    {
        return response()->json(['data' => ['status' => 'clarify', 'question' => $e->getMessage(), 'options' => $e->options, 'missing' => $e->missing]]);
    }

    private function fail(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }

    private function who(Request $request): string
    {
        return (int) $request->headers->get('X-Company-Id', 0).':'.(int) $request->headers->get('X-User-Id', 0);
    }
}
