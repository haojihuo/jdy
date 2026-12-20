<?php

namespace App\Domain\Attachments;

use App\Domain\Generation\Turn\TurnNarrator;
use App\Domain\Generation\Turn\TurnStream;
use Illuminate\Support\Sleep;

/**
 * 用户发送时附件可能还在识别（识别在上传请求的响应之后才跑）。任务里先等它们有结果再开始理解需求，
 * 最多等 ai_models.attachments.wait_seconds 秒；没等到或识别失败的说清楚是哪一份，然后照常往下走。
 */
class AttachmentWaiter
{
    private const STATUS_KEY = 'attachments';

    public function wait(TurnStream $turn, int $companyId, int $sessionId, ?int $messageId): void
    {
        if ($messageId === null || $messageId <= 0) {
            return;
        }

        $load = static fn () => AiSessionAttachment::query()
            ->where('company_id', $companyId)
            ->where('session_id', $sessionId)
            ->where('message_id', $messageId)
            ->orderBy('id')
            ->get(['id', 'filename', 'status', 'error']);
        $unfinished = static fn ($items) => $items->filter(static fn (AiSessionAttachment $a): bool => $a->isUnfinished());

        $items = $load();

        if ($items->isEmpty()) {
            return;
        }

        if ($unfinished($items)->isNotEmpty()) {
            $turn->status(self::STATUS_KEY, TurnNarrator::READING_ATTACHMENTS);
        }

        $limit = max(0, (int) (AttachmentService::cfg()['wait_seconds'] ?? 90));

        for ($waited = 0; $waited < $limit && $unfinished($items)->isNotEmpty(); $waited++) {
            $turn->heartbeat();
            Sleep::for(1)->seconds();
            $items = $load();
        }

        $names = static fn ($list): string => $list->map(static fn (AiSessionAttachment $a): string => '「'.$a->filename.'」')->implode('、');
        $pending = $unfinished($items);
        $failed = $items->filter(static fn (AiSessionAttachment $a): bool => $a->status === AiSessionAttachment::STATUS_FAILED);
        $done = $items->count() - $pending->count() - $failed->count();

        $turn->statusDone(self::STATUS_KEY, match (true) {
            $pending->isNotEmpty() => '附件'.$names($pending).'还没读完，先按已有内容继续',
            $failed->isNotEmpty() => '附件'.$names($failed).'没能读出来，先按其余内容继续',
            default => '已读取 '.$done.' 份附件',
        });

        // 状态行只留最后一句：两种情况同时出现时，没读出来的那几份另说一句
        if ($pending->isNotEmpty() && $failed->isNotEmpty()) {
            $turn->status('attachments_failed', '附件'.$names($failed).'没能读出来', 'done');
        }
    }
}
