<?php

namespace Tests\Unit;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Llm\ModelRegistry;
use App\Llm\PayloadShaper;
use Tests\TestCase;

class PayloadShaperTest extends TestCase
{
    private function shape(string $model, ChatRequest $req): array
    {
        $reg = new ModelRegistry;
        $spec = $reg->spec($model);

        return (new PayloadShaper)->shape($spec, (string) $reg->provider($spec->provider)['thinking_style'], $req);
    }

    public function test_deepseek_thinking_switch_and_effort(): void
    {
        $p = $this->shape('deepseek-flash', ChatRequest::prompt('hi')->with(['thinking' => false]));
        $this->assertSame(['type' => 'disabled'], $p['thinking']);
        $this->assertArrayNotHasKey('reasoning_effort', $p);

        $p = $this->shape('deepseek-flash', ChatRequest::prompt('hi')->with(['thinking' => true, 'effort' => 'low']));
        $this->assertSame(['type' => 'enabled'], $p['thinking']);
        $this->assertSame('high', $p['reasoning_effort'], 'DeepSeek 没有 low，降级为 high');
    }

    public function test_zhipu_always_thinking_even_if_asked_off(): void
    {
        $p = $this->shape('glm-5.3', ChatRequest::prompt('hi')->with(['thinking' => false, 'effort' => 'max']));
        $this->assertSame(['type' => 'enabled'], $p['thinking']);
        $this->assertSame('max', $p['reasoning_effort']);
    }

    public function test_kimi_k3_only_effort_and_no_sampling_params(): void
    {
        $p = $this->shape('kimi-k3', ChatRequest::prompt('hi')->with(['thinking' => false, 'effort' => 'low', 'temperature' => 0.2]));
        $this->assertArrayNotHasKey('thinking', $p);
        $this->assertSame('low', $p['reasoning_effort']);
        $this->assertArrayNotHasKey('temperature', $p, 'Kimi 温度固定，不能传');
    }

    public function test_kimi_k27_code_sends_no_thinking_params(): void
    {
        $p = $this->shape('kimi-k2.7-code', ChatRequest::prompt('hi')->with(['thinking' => false, 'effort' => 'max']));
        $this->assertArrayNotHasKey('thinking', $p);
        $this->assertArrayNotHasKey('reasoning_effort', $p);
    }

    public function test_kimi_k26_uses_thinking_type(): void
    {
        $p = $this->shape('kimi-k2.6', ChatRequest::prompt('hi')->with(['thinking' => false]));
        $this->assertSame(['type' => 'disabled'], $p['thinking']);
    }

    public function test_ark_and_qwen_styles(): void
    {
        $p = $this->shape('doubao-seed-2-1-pro-260915', ChatRequest::prompt('hi')->with(['thinking' => true]));
        $this->assertSame(['type' => 'enabled'], $p['thinking']);

        $p = $this->shape('qwen3.8-max', ChatRequest::prompt('hi')->with(['thinking' => false]));
        $this->assertFalse($p['enable_thinking']);
        $this->assertArrayNotHasKey('thinking', $p);
    }

    public function test_reasoning_content_is_echoed_only_for_preserving_models(): void
    {
        $msgs = [ChatMessage::user('q'), ChatMessage::assistant('a', 'because...'), ChatMessage::user('q2')];
        $k3 = $this->shape('kimi-k3', ChatRequest::of($msgs));
        $this->assertSame('because...', $k3['messages'][1]['reasoning_content']);

        $ds = $this->shape('deepseek-flash', ChatRequest::of($msgs));
        $this->assertArrayNotHasKey('reasoning_content', $ds['messages'][1]);
    }

    public function test_json_mode_tools_and_images(): void
    {
        $req = ChatRequest::of([ChatMessage::userWithImages('看图', ['data:image/png;base64,AAAA'])])
            ->with(['jsonMode' => true, 'tools' => [['type' => 'function', 'function' => ['name' => 'f', 'parameters' => ['type' => 'object']]]], 'toolChoice' => 'auto', 'maxTokens' => 77]);
        $p = $this->shape('glm-5.3-flash', $req);
        $this->assertSame(['type' => 'json_object'], $p['response_format']);
        $this->assertSame('auto', $p['tool_choice']);
        // glm-5.3-flash 始终思考：正文预算 77 + 默认档位思考余量 4096
        $this->assertSame(77 + 4096, $p['max_tokens']);
        $this->assertSame('image_url', $p['messages'][0]['content'][1]['type']);
        $this->assertTrue($req->needsVision());
    }

    public function test_zhipu_tools_cap_max_tokens(): void
    {
        $req = ChatRequest::prompt('hi')->with([
            'maxTokens' => 16384, 'effort' => 'max',
            'tools' => [['type' => 'function', 'function' => ['name' => 'search']]],
        ]);
        $p = $this->shape('glm-5.3', $req);
        $this->assertSame(16384, $p['max_tokens'], '智谱 + tools 时 16384+余量会被封顶，避免 1210');
        $plain = $this->shape('glm-5.3', ChatRequest::prompt('hi')->with(['maxTokens' => 16384, 'effort' => 'max']));
        $this->assertSame(16384 + 16384, $plain['max_tokens'], '不带 tools 不封顶');
    }

    public function test_empty_tool_properties_encode_as_object(): void
    {
        $tools = [
            ['type' => 'function', 'function' => ['name' => 'noargs', 'parameters' => ['type' => 'object', 'properties' => [], 'required' => []]]],
            ['type' => 'function', 'function' => ['name' => 'search', 'parameters' => ['type' => 'object', 'properties' => ['q' => ['type' => 'string']], 'required' => ['q']]]],
        ];
        $p = $this->shape('glm-5.3', ChatRequest::prompt('hi')->with(['tools' => $tools]));
        $json = json_encode($p['tools']);
        $this->assertStringContainsString('"properties":{}', $json, '空 properties 必须是 {}（智谱 1210 的根因）');
        $this->assertStringContainsString('"properties":{"q":', $json);
        $this->assertStringContainsString('"required":[]', $json, 'required 仍是数组');

        $pm = json_encode(\App\Pm\Agent\PmTools::schemas());
        $this->assertStringNotContainsString('"properties":[]', $pm, 'PmTools 自身的 schema 也不能出现 []');
    }

    public function test_reasoning_headroom_only_when_thinking(): void
    {
        $req = ChatRequest::prompt('1+1')->with(['maxTokens' => 64, 'thinking' => false]);
        $this->assertSame(64 + 2048, $this->shape('glm-5.3-flashx', $req->with(['effort' => 'low']))['max_tokens'], 'always 思考的模型不理会 thinking=false');
        $this->assertSame(64, $this->shape('deepseek-flash', $req)['max_tokens'], 'switchable 模型关掉思考就不加余量');
        $this->assertSame(64 + 8192, $this->shape('deepseek-flash', $req->with(['thinking' => true, 'effort' => 'high']))['max_tokens']);
        $this->assertSame(64 + 16384, $this->shape('kimi-k3', $req->with(['effort' => 'max']))['max_tokens']);
    }
}
