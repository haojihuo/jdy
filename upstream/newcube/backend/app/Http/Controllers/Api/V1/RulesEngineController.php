<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\LowCode\RulesEngine\RuleEvaluationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 规则引擎网关控制器。
 * 负责输入契约校验，并将计算请求路由到 remote 或 local 规则服务。
 */
class RulesEngineController extends Controller
{
    /**
     * 注入规则评估服务实例。
     */
    public function __construct(
        private readonly RuleEvaluationService $rules
    ) {}

    /**
     * 执行规则评估并返回结果。
     */
    public function evaluate(Request $request)
    {
        // 规则 DSL 在此只做结构校验，避免不完整规则进入领域层。
        $data = $request->validate([
            'context' => 'required|array',
            'rules' => 'required|array',
            'rules.*.field' => 'required|string',
            'rules.*.op' => 'required|string',
            'rules.*.value' => 'nullable',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.rules_url').'/api/v1/rules/evaluate', $data);

            return response()->json($r->json(), $r->status());
        }

        return response()->json(
            $this->rules->evaluate($data['context'], $data['rules'])
        );
    }
}
