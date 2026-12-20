<?php

namespace App\Http\Controllers;

use App\Http\Concerns\ResolvesRequestContext;
use App\Speech\SpeechService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 语音转文字（表单输入框的「语音输入」）。
 *
 * 任何登录成员可用（AiAccessControl 里 speech/* 对成员放开）：用的人是填表的人，通常不在 AI 工作台名单里。
 * 能用多少由套餐的「语音转文字」额度管（SpeechService 里向 billing 预留 / 记用量），这里不看 AI 额度。
 */
class SpeechController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(private readonly SpeechService $speech) {}

    /** 现在能不能用、本月用了多少（不花钱） */
    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->speech->status($this->companyId($request))]);
    }

    /** 识别一段录音：audio = base64 的 WAV（16 kHz、16 位、单声道，最长 60 秒） */
    public function recognize(Request $request): JsonResponse
    {
        $data = $request->validate([
            // 60 秒的录音 base64 以后约 256 万个字符
            'audio' => ['required', 'string', 'max:2800000'],
            // 浏览器给这一段录音起的号：重发时带同一个，不重复识别、不重复计时。
            // 放在请求体里——网关透传只带固定的几个请求头，Idempotency-Key 头到不了这里
            'key' => ['nullable', 'string', 'max:100'],
            'context' => ['nullable', 'array'],
            'context.system_key' => ['nullable', 'string', 'max:128'],
            'context.column_key' => ['nullable', 'string', 'max:128'],
            'context.field_id' => ['nullable', 'string', 'max:128'],
            'context.field_label' => ['nullable', 'string', 'max:128'],
        ]);

        $context = [];
        foreach (['system_key', 'column_key', 'field_id', 'field_label'] as $k) {
            if (is_string($data['context'][$k] ?? null) && $data['context'][$k] !== '') {
                $context[$k] = $data['context'][$k];
            }
        }

        $result = $this->speech->recognize(
            $this->companyId($request),
            $this->userId($request),
            $data['audio'],
            $context,
            ($data['key'] ?? null) ?: $request->headers->get('Idempotency-Key'),
        );

        return response()->json(['data' => $result]);
    }
}
