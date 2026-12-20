<?php

namespace App\Infrastructure\Llm;

use App\Domain\Generation\Turn\TurnContext;
use Illuminate\Support\Facades\Log;

/**
 * 「这一次任务用哪个模型、要不要深度思考」（契约 30 · 2.3）。
 *
 * 用户在对话框里的选择存在会话上（prefs_json），任务开跑时 run() 把它放进一个进程内的静态槽位，
 * ModelGateway 每次调用时来取。worker 是常驻进程，所以必须 try/finally 还原：
 *  - 没有偏好的任务（老会话）也会压一个「空」进来，绝不会沿用外层任务或别的企业的选择；
 *  - 任务里套任务（sync 队列、对话收尾拉起流水线）按栈还原。
 *
 * 只影响 chat 用途（澄清 / 目录 / 字段 / 对话这些主链路）；看图、联网、小判断仍按平台配置走。
 * 用户选的模型用不了时退回「自动」，本次任务里不再反复试它，并在回合里说一句。
 */
final class ModelScope
{
    public const AUTO = 'auto';

    private static ?self $current = null;

    private bool $dropped = false;

    private bool $deepPaused = false;

    private function __construct(
        private readonly ?Endpoint $endpoint,
        private readonly string $label,
        /** null = 老会话，没有表达过偏好 */
        private readonly ?bool $deepThink,
    ) {}

    /**
     * @template T
     *
     * @param  array<string, mixed>|null  $prefs  {model, deep_think}；null = 没有偏好
     * @param  callable(): T  $fn
     * @return T
     */
    public static function run(?array $prefs, callable $fn): mixed
    {
        $previous = self::$current;

        try {
            self::$current = self::resolve($prefs);

            return $fn();
        } finally {
            self::$current = $previous;
        }
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    /**
     * 这一小段不做深度思考（例如给需求匹配专家：只是内部判断，不值得让用户多等）。
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function withoutDeepThink(callable $fn): mixed
    {
        $scope = self::$current;
        if ($scope === null) {
            return $fn();
        }
        $before = $scope->deepPaused;
        $scope->deepPaused = true;

        try {
            return $fn();
        } finally {
            $scope->deepPaused = $before;
        }
    }

    /** null = 没有表达过偏好（老会话），true / false = 用户明确选过 */
    public static function deepThink(): ?bool
    {
        $scope = self::$current;

        return $scope?->deepThink === null ? null : ($scope->deepThink && ! $scope->deepPaused);
    }

    /**
     * 把用户选的端点排到最前面；原来的主备次序跟在后面，它失败了照样往后换。
     *
     * @param  list<Endpoint>  $chain
     * @return list<Endpoint>
     */
    public static function order(string $purpose, array $chain): array
    {
        $scope = self::$current;
        if ($purpose !== 'chat' || $scope === null || $scope->endpoint === null || $scope->dropped) {
            return $chain;
        }
        $rest = array_values(array_filter($chain, static fn (Endpoint $e): bool => $e->id !== $scope->endpoint->id));

        return [$scope->endpoint, ...$rest];
    }

    /** 网关发现某个端点不行、准备换下一个时调用；换掉的正是用户选的那个，就告诉用户一声 */
    public static function failedOver(string $purpose, Endpoint $e): void
    {
        $scope = self::$current;
        if ($purpose === 'chat' && $scope !== null && ! $scope->dropped && $scope->endpoint?->id === $e->id) {
            $scope->drop();
        }
    }

    private function drop(): void
    {
        $this->dropped = true;
        self::notice($this->label);
    }

    private static function notice(string $label): void
    {
        TurnContext::status('model_fallback', '您选的「'.$label.'」暂时用不了，这次已自动换用其它模型', 'done');
    }

    /** @param  array<string, mixed>|null  $prefs */
    private static function resolve(?array $prefs): self
    {
        if ($prefs === null) {
            return new self(null, '', null);
        }
        $deep = (bool) ($prefs['deep_think'] ?? false);
        $key = (string) ($prefs['model'] ?? self::AUTO);
        if ($key === '' || $key === self::AUTO) {
            return new self(null, '', $deep);
        }

        $registry = app(ModelRegistry::class);
        $model = $registry->studioModels()[$key] ?? null;
        $label = (string) ($model['label'] ?? config("ai_models.studio.models.{$key}.label", '所选模型'));
        // 选的时候还能用、现在没了（平台撤了密钥 / 收回了这个选项），或者它正被熔断歇着：直接按自动走
        if ($model === null || app(ModelHealth::class)->resting('chat', $model['endpoint'])) {
            Log::info('ai.llm.studio_model_unavailable', ['key' => $key]);
            self::notice($label);

            return new self(null, '', $deep);
        }

        return new self($model['endpoint'], $label, $deep);
    }
}
