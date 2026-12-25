<?php

namespace App\Jdy2;

use Illuminate\Http\JsonResponse;

/**
 * 正式提交没过服务端把关（必填 / 不能选自己）。是 InvalidArgumentException 的子类：
 * 导入等内部调用方照旧按「这一行失败 + 提示」处理；表单页面的提交由 FormInstancesController 转成校验规则同款的 422。
 */
final class SubmitGuardFailed extends \InvalidArgumentException
{
    /** @param list<array{field: string, rule_id: string, message: string}> $errors */
    public function __construct(public readonly array $errors)
    {
        $first = (string) ($errors[0]['message'] ?? '提交的数据没有通过校验');
        parent::__construct(count($errors) > 1 ? $first.'（共 '.count($errors).' 处）' : $first);
    }

    /** 与校验规则同一格式：页面把 errors 按 field（字段标识）显示在字段下方 */
    public function toResponse(): JsonResponse
    {
        return response()->json([
            'code' => 'FORM_RULE_VIOLATION',
            'message' => (string) ($this->errors[0]['message'] ?? '提交的数据没有通过校验'),
            'data' => ['errors' => array_values($this->errors)],
        ], 422);
    }
}
