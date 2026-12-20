<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Domain\Expert\KnowledgeCompiler;
use App\Models\AiExpertKnowledge;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * 编译一篇投喂的知识。
 *
 * 用任务而不是在请求里直接跑：一份十几万字的规范要切几十段、每段一次模型调用，
 * 前端拿着一个转圈的请求等三分钟必然先超时。派发之后接口立刻返回，前端轮询
 * status 字段看进展。
 *
 * 派发方式是 afterResponse（见 KnowledgeController）：本地开发跑的是
 * QUEUE_CONNECTION=sync，没有常驻 worker，afterResponse 能在响应发出之后接着跑，
 * 不需要额外起进程；线上换成真队列时这个类不用改。
 */
class CompileKnowledgeJob implements ShouldQueue
{
    use Queueable;

    /** 模型调用慢，给足时间；分段并发已经把最坏情况压下来了 */
    public int $timeout = 900;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    /**
     * 不自动重试：编译失败绝大多数是资料本身的问题（喂了张图片、内容不是规范），
     * 重试只会再烧一遍 token。重试交给用户点「重新编译」。
     */
    public int $tries = 1;

    public function __construct(private readonly int $knowledgeId) {}

    public function handle(KnowledgeCompiler $compiler): void
    {
        $knowledge = AiExpertKnowledge::query()->find($this->knowledgeId);

        if ($knowledge === null) {
            return;
        }
        // 内置专家（company_id 为空）的编译是平台维护，不记企业账
        UsageContext::current()->set((int) ($knowledge->expert?->company_id ?? 0), (int) ($knowledge->created_by ?? 0), UsageContext::SCENE_EXPERT, 'knowledge', (int) $knowledge->id);

        $compiler->compile($knowledge);
    }

    /**
     * 任务崩了（超时、进程被杀）也要把状态落定。
     *
     * 否则这条知识永远停在 compiling，前端会一直转圈等一个不会来的结果。
     */
    public function failed(?Throwable $e): void
    {
        AiExpertKnowledge::query()
            ->whereKey($this->knowledgeId)
            ->where('status', AiExpertKnowledge::STATUS_COMPILING)
            ->update([
                'status' => AiExpertKnowledge::STATUS_FAILED,
                'compile_error' => mb_substr('编译中断：'.($e?->getMessage() ?? '未知原因'), 0, 1000),
            ]);
    }
}
