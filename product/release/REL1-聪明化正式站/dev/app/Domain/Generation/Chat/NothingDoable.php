<?php

namespace App\Domain\Generation\Chat;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * 出方案时模型如实说「这句话里没有一处能改」（nothing_doable）。不是失败：ProposalService 已把
 * 回答记成一条消息，调用方把它当普通回答收尾，会话保持原状态，桌上原有的方案不动（会话 35）。
 */
final class NothingDoable extends RuntimeException
{
    public function __construct(public readonly string $reply)
    {
        parent::__construct($reply);
    }

    /** ChatService / RunChatJob 统一用的回合结果（和提问回答同一形状） */
    public function payload(string $intentKind = 'proposal_needed'): array
    {
        return [
            'kind' => 'question',
            'status_hint' => 'cannot',
            'intent' => ['kind' => $intentKind, 'source' => 'model', 'reason' => '没有能落成改动的部分，照实回答'],
            'reply' => $this->reply,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => null,
        ];
    }

    /** 老的同步接口（不走回合）直接收到它时，也按普通回答返回，不报 500 */
    public function render(): JsonResponse
    {
        $data = $this->payload();
        unset($data['proposal']);

        return response()->json(['data' => $data + ['proposal' => null, 'rejected' => [], 'action_id' => null]]);
    }
}
