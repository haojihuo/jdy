<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\RulesEngineController;
use Illuminate\Http\Request;
use Tests\TestCase;

/** S13 低危 L3：一次最多计算 200 条规则，超过的不做逐条校验直接 422 */
class Jdy2RulesLimitTest extends TestCase
{
    private function run_(int $n): \Symfony\Component\HttpFoundation\Response
    {
        config(['atomic.mode' => 'local']);
        $rules = array_fill(0, $n, ['field' => 'a', 'op' => 'eq', 'value' => 1]);

        return app(RulesEngineController::class)->evaluate(Request::create('/api/v1/rules/evaluate', 'POST', ['context' => ['a' => 1], 'rules' => $rules]));
    }

    public function test_rules_are_capped(): void
    {
        $this->assertSame(200, $this->run_(200)->getStatusCode());
        $t = microtime(true);
        $this->assertSame(422, $this->run_(3000)->getStatusCode());
        $this->assertLessThan(1.0, microtime(true) - $t);
    }
}
