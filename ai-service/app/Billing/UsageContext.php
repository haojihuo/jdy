<?php

namespace App\Billing;

/**
 * 「这次模型调用算谁的」——请求 / 队列任务级别的上下文（容器单例）。
 *
 * DeepSeekClient 不知道企业和场景，只负责在拿到结果时回调 UsageRecorder；
 * 记账用的 company / user / scene / ref 由 PlanGate 中间件（同步请求）和各个 Job（队列）在开跑前写到这里。
 * 没有 company 的调用（命令行、内置专家维护）不记账。
 */
final class UsageContext
{
    public const SCENE_GENERATE = 'generate';

    public const SCENE_MODIFY = 'modify';

    public const SCENE_CHAT = 'chat';

    public const SCENE_DEMO = 'demo';

    public const SCENE_EXPERT = 'expert';

    public const SCENE_INSIGHT = 'insight';

    public const SCENE_REPORT = 'report';

    public const SCENE_TOOL = 'tool';

    public const SCENE_GUIDE = 'guide';

    public const SCENE_OTHER = 'other';

    // 写死系统（hardsys 控制面经 POST /internal/usage 回报，同一本账）
    public const SCENE_HARDSYS_RESEARCH = 'hardsys_research';

    public const SCENE_HARDSYS_PM = 'hardsys_pm';

    public const SCENE_HARDSYS_PLAN = 'hardsys_plan';

    public const SCENE_HARDSYS_PROTO = 'hardsys_proto';

    public const SCENE_HARDSYS_PIPELINE = 'hardsys_pipeline';

    public const SCENE_HARDSYS_OTHER = 'hardsys_other';

    // 自定义页面的 AI 助手（page-service 经 POST /internal/usage 回报，同一本账）
    public const SCENE_CUSTOM_PAGE = 'custom_page';

    public const SCENE_LABELS = [
        self::SCENE_GENERATE => '生成系统',
        self::SCENE_MODIFY => '对话修改',
        self::SCENE_CHAT => '工作台对话',
        self::SCENE_DEMO => '演示数据',
        self::SCENE_EXPERT => '专家知识',
        self::SCENE_INSIGHT => 'AI 问数',
        self::SCENE_REPORT => '问数报告',
        self::SCENE_TOOL => 'AI 小工具',
        self::SCENE_HARDSYS_RESEARCH => '写死系统·联网研究',
        self::SCENE_HARDSYS_PM => '写死系统·产品经理',
        self::SCENE_HARDSYS_PLAN => '写死系统·计划书',
        self::SCENE_HARDSYS_PROTO => '写死系统·原型',
        self::SCENE_HARDSYS_PIPELINE => '写死系统·代码流水线',
        self::SCENE_HARDSYS_OTHER => '写死系统·其它',
        self::SCENE_CUSTOM_PAGE => '自定义页面·AI 助手',
        self::SCENE_GUIDE => '平台教程问答',
        self::SCENE_OTHER => '其它',
    ];

    private int $companyId = 0;

    private ?int $userId = null;

    private string $scene = self::SCENE_OTHER;

    private ?string $refType = null;

    private ?int $refId = null;

    /** 本次请求 / 任务已经过了额度检查的企业（见 QuotaGuard：同一动作内只判一次，进行中不中断） */
    private int $admittedCompanyId = 0;

    /** 本次请求 / 任务已经花掉的点（单次 AI 任务上限 ai_run_max_points 用，见 QuotaGuard） */
    private float $spent = 0.0;

    /** 按「一轮」预占的动作的预算（RT4-2，见 RoundBudget）；没有就是 null */
    private ?RoundBudget $round = null;

    /** @var list<array{b: ?string, p: float}>|null 下一行账要从哪几笔 billing 预留里扣（UsageRecorder 放，AiBilling::ledgerCreated 取） */
    private ?array $commitParts = null;

    public static function current(): self
    {
        return app(self::class);
    }

    public function set(int $companyId, ?int $userId = null, string $scene = self::SCENE_OTHER, ?string $refType = null, ?int $refId = null): self
    {
        $this->companyId = max(0, $companyId);
        if ($this->admittedCompanyId !== $this->companyId) {
            $this->admittedCompanyId = 0;
        }
        $this->userId = $userId !== null && $userId > 0 ? $userId : null;
        $this->scene = array_key_exists($scene, self::SCENE_LABELS) ? $scene : self::SCENE_OTHER;
        $this->refType = $refType;
        $this->refId = $refId !== null && $refId > 0 ? $refId : null;
        $this->spent = 0.0;
        $this->round = null;

        return $this;
    }

    /** 只换场景 / 关联对象，企业和用户不变（同一请求里先建会话再跑流水线之类） */
    public function tag(string $scene, ?string $refType = null, ?int $refId = null): self
    {
        $this->scene = array_key_exists($scene, self::SCENE_LABELS) ? $scene : $this->scene;
        if ($refType !== null) {
            $this->refType = $refType;
            $this->refId = $refId !== null && $refId > 0 ? $refId : null;
        }

        return $this;
    }

    public function clear(): void
    {
        $this->companyId = 0;
        $this->userId = null;
        $this->scene = self::SCENE_OTHER;
        $this->refType = null;
        $this->refId = null;
        $this->admittedCompanyId = 0;
        $this->spent = 0.0;
        $this->round = null;
    }

    public function addSpent(float $points): void
    {
        $this->spent += max(0.0, $points);
        if ($this->round !== null && $this->round->companyId === $this->companyId) {
            $this->round->spend($points);
        }
    }

    /** @param  list<array{b: ?string, p: float}>  $parts */
    public function stageCommitParts(array $parts): void
    {
        $this->commitParts = $parts;
    }

    /** @return list<array{b: ?string, p: float}>|null 取走（只用一次） */
    public function takeCommitParts(): ?array
    {
        $parts = $this->commitParts;
        $this->commitParts = null;

        return $parts;
    }

    public function startRound(RoundBudget $round): void
    {
        $this->round = $round;
    }

    /** 当前企业这一轮的预算（换了企业的不算） */
    public function round(): ?RoundBudget
    {
        return $this->round !== null && $this->round->companyId === $this->companyId && ! $this->round->finished ? $this->round : null;
    }

    public function spent(): float
    {
        return $this->spent;
    }

    public function admit(): void
    {
        $this->admittedCompanyId = $this->companyId;
    }

    public function admitted(): bool
    {
        return $this->companyId > 0 && $this->admittedCompanyId === $this->companyId;
    }

    public function hasCompany(): bool
    {
        return $this->companyId > 0;
    }

    public function companyId(): int
    {
        return $this->companyId;
    }

    public function userId(): ?int
    {
        return $this->userId;
    }

    public function scene(): string
    {
        return $this->scene;
    }

    public function refType(): ?string
    {
        return $this->refType;
    }

    public function refId(): ?int
    {
        return $this->refId;
    }
}
