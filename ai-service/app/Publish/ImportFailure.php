<?php

namespace App\Publish;

use RuntimeException;

/**
 * 一次落库调用失败。
 *
 * 带上对象类型与蓝图 key，这样进度里报出来的错能直接告诉用户
 * 「是哪张表单的哪个对象没建成」，而不是一句 500。
 */
class ImportFailure extends RuntimeException
{
    /**
     * 套餐额度打满时数据工厂回的业务码。
     *
     * 额度截断连带的失败（报表没建成，报表页也就没数据）也标这个码，这样
     * 「这次只是额度不够」能从失败清单里一眼认出来，不必再去猜措辞。
     */
    public const QUOTA_EXCEEDED = 'PLAN_DATA_FACTORY_QUOTA_EXCEEDED';

    /**
     * 报表的数据源表单里还一条数据都没有。
     *
     * 数据工厂发布时要用真实数据跑一遍图来推导输出列，分组节点遇到空表推不出来，
     * 就回「输出字段无法从上游推导」。刚生成的系统表单必然是空的，所以这不是
     * 蓝图的错，也不是用户能在工作台里修的 —— 等表单录了数据再续传就好。
     */
    public const SOURCE_EMPTY = 'DATA_FLOW_SOURCE_EMPTY';

    /**
     * 报表、数据流、单据生成规则被套餐挡下，跳过没建（见 PlanLimits）。是本服务自己的码，不是下游回的：
     * 下游的 402 / 403 里还有点数不足、没权限、别的付费功能，那些不能一起跳过。
     */
    public const PLAN_LIMIT = 'PLAN_LIMIT';

    /** 「系统主体是好的，只差几张报表」的那几种失败：不该把整次发布判成失败 */
    public const SOFT_CODES = [self::QUOTA_EXCEEDED, self::SOURCE_EMPTY, self::PLAN_LIMIT];

    public static function isSoft(?string $remoteCode): bool
    {
        return $remoteCode !== null && in_array($remoteCode, self::SOFT_CODES, true);
    }

    /** 失败清单里一条的性质（H2 2026-12-20）：给「继续发布」提示措辞用，不影响导入流程本身 */
    public const KIND_SOFT = 'soft';

    /** 下游服务临时故障：5xx、连不上、对方库表缺列缺表。隔一会儿「继续发布」多半就好 */
    public const KIND_RETRYABLE = 'retryable';

    /** 跟着别的对象一起没建成（报表没建成 → 报表页没数据）：前者补上它就跟着补上 */
    public const KIND_DEPENDENT = 'dependent';

    /** 对象已经建好，只是附带设置（定时刷新）没配上 */
    public const KIND_NOTICE = 'notice';

    /** 平台拒收（4xx / 校验不过）：多半要先改设计再续传 */
    public const KIND_NEEDS_FIX = 'needs_fix';

    /** 连接失败、服务端异常、对方库表结构不对 —— 这些都不是用户设计的问题 */
    private const TRANSIENT_PATTERN = '/SQLSTATE\[(42S02|42S22|HY000|08\d{3}|40001)\]|Connection refused|Connection reset|cURL error (6|7|28|35|52|56)|timed? ?out|Could not resolve host|Server Error|Bad Gateway|Service Unavailable|Gateway Time-?out|服务暂不可用|连接失败/i';

    /**
     * 给失败清单里的一条（toArray() 的形状）归类。
     *
     * 只看 http_status / remote_code / message，纯函数，老记录也能归：
     * 会话 119 那 3 条数据工厂 500/502（remote_code 为 null）归 retryable，
     * 两条「对应的报表没有建成」的报表页归 dependent。
     *
     * @param  array<string, mixed>  $error
     */
    public static function kindOf(array $error): string
    {
        $code = $error['remote_code'] ?? null;
        $status = (int) ($error['http_status'] ?? 0);
        $message = (string) ($error['message'] ?? '');
        $step = (string) ($error['step'] ?? '');

        if (is_string($code) && self::isSoft($code)) {
            return self::KIND_SOFT;
        }

        if (str_contains($message, '定时刷新没配上')) {
            return self::KIND_NOTICE;
        }

        if ($step === 'pages' && $status === 0 && str_contains($message, '报表没有建成')) {
            return self::KIND_DEPENDENT;
        }

        if ($status >= 500 || $status === 429 || $status === 408) {
            return self::KIND_RETRYABLE;
        }

        if (preg_match(self::TRANSIENT_PATTERN, $message) === 1) {
            return self::KIND_RETRYABLE;
        }

        return self::KIND_NEEDS_FIX;
    }

    /** @param  array<string, mixed>  $error */
    public static function isRetryable(array $error): bool
    {
        return self::kindOf($error) === self::KIND_RETRYABLE;
    }

    public function __construct(
        public readonly string $step,
        public readonly string $objectKey,
        string $message,
        public readonly int $httpStatus = 0,
        public readonly ?string $remoteCode = null,
        /** @var array<string, mixed> 下游回包里的 data（额度类拒绝据此认是哪一项） */
        public readonly array $data = [],
    ) {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'step' => $this->step,
            'object_key' => $this->objectKey,
            'message' => $this->getMessage(),
            'http_status' => $this->httpStatus,
            'remote_code' => $this->remoteCode,
        ];
    }
}
