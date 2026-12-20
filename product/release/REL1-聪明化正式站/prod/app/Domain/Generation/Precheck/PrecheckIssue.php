<?php

namespace App\Domain\Generation\Precheck;

/**
 * 一条导入前校验问题。
 *
 * 和 ValidationIssue 的区别在 locator：ValidationIssue 的 path 是给模型回灌用的
 * 蓝图路径，而这里要让人点一下就跳到出错的那个字段 —— 前端需要的是
 * 「哪个阶段、哪张表单、哪个字段」这种结构化坐标，不是一条字符串路径。
 */
class PrecheckIssue
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    /** 六类规则，对应前端问题清单的分组 */
    public const CATEGORY_OUTLINE = 'outline';

    public const CATEGORY_FIELD = 'field';

    public const CATEGORY_RELATION = 'relation';

    public const CATEGORY_APPROVAL = 'approval';

    public const CATEGORY_PRINT = 'print';

    public const CATEGORY_DATA_FLOW = 'data_flow';

    public function __construct(
        public readonly string $level,
        public readonly string $category,
        public readonly string $code,
        public readonly string $message,
        /** 人工怎么改。error 必须给，否则用户只知道坏了不知道怎么办 */
        public readonly ?string $suggestion = null,
        /** @var array<string, mixed> 可点击定位坐标 */
        public readonly array $locator = [],
    ) {}

    public static function error(
        string $category,
        string $code,
        string $message,
        ?string $suggestion = null,
        array $locator = [],
    ): self {
        return new self(self::ERROR, $category, $code, $message, $suggestion, $locator);
    }

    public static function warning(
        string $category,
        string $code,
        string $message,
        ?string $suggestion = null,
        array $locator = [],
    ): self {
        return new self(self::WARNING, $category, $code, $message, $suggestion, $locator);
    }

    public function isError(): bool
    {
        return $this->level === self::ERROR;
    }

    public function toArray(): array
    {
        return array_filter([
            'level' => $this->level,
            'category' => $this->category,
            'code' => $this->code,
            'message' => $this->message,
            'suggestion' => $this->suggestion,
            'locator' => $this->locator === [] ? null : $this->locator,
        ], static fn ($v): bool => $v !== null);
    }

    /** @param array<string, mixed> $extra */
    public static function locator(string $stage, array $extra = []): array
    {
        return array_filter(['stage' => $stage] + $extra, static fn ($v): bool => $v !== null && $v !== '');
    }
}
