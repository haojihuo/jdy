<?php

namespace App\Domain\Context\Conversation;

/**
 * 对话里的一个单位：工作台是一条消息，AI 问数和教程问答是一轮（一问一答）。
 * $raw 是原来交给模型的那份（问数的消息数组、教程问答的 history 项），最近几轮照原样交回去，提示词不变。
 */
final class ConversationUnit
{
    /**
     * @param  list<array{role: string, text: string}>  $lines  role = user | ai
     */
    public function __construct(
        public readonly int $id,
        public readonly array $lines,
        public readonly mixed $raw = null,
    ) {}

    public function chars(): int
    {
        $n = 0;
        foreach ($this->lines as $l) {
            $n += mb_strlen($l['text']);
        }

        return $n;
    }
}
