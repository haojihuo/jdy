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

    /** 「系统主体是好的，只差几张报表」的那几种失败：不该把整次发布判成失败 */
    public const SOFT_CODES = [self::QUOTA_EXCEEDED, self::SOURCE_EMPTY];

    public static function isSoft(?string $remoteCode): bool
    {
        return $remoteCode !== null && in_array($remoteCode, self::SOFT_CODES, true);
    }

    public function __construct(
        public readonly string $step,
        public readonly string $objectKey,
        string $message,
        public readonly int $httpStatus = 0,
        public readonly ?string $remoteCode = null,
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
