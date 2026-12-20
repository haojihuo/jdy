<?php

namespace App\Modules\Flow\Definition;

/**
 * 节点类型（P2 §3.3）。每种类型 = 企业端一个固定组件 + 平台端一个固定组件 + 一份配置。
 *   actor：E 企业办理 / P 平台办理 / S 系统自动
 *   ports：出口桩；required：发布时必须连线的出口（其余可缺省走默认，见 DEFAULT_OUT）
 *   human：「需要人办理」（V6 判断纯自动环用）
 *   reserved：一期预留（画布可见、置灰，发布时报错）
 */
final class NodeTypes
{
    public const TYPES = [
        'start' => ['name' => '开始', 'actor' => 'S', 'ports' => ['next'], 'required' => ['next']],
        'end_pass' => ['name' => '结束（通过）', 'actor' => 'S', 'ports' => [], 'required' => []],
        'end_reject' => ['name' => '结束（驳回）', 'actor' => 'S', 'ports' => [], 'required' => []],
        'form' => ['name' => '提交表单', 'actor' => 'E', 'ports' => ['next'], 'required' => ['next'], 'human' => true],
        'upload' => ['name' => '上传文件 / 合同', 'actor' => 'E', 'ports' => ['next'], 'required' => ['next'], 'human' => true],
        'esign' => ['name' => '在线签署', 'actor' => 'E', 'ports' => ['next'], 'required' => ['next'], 'human' => true, 'reserved' => true],
        'review' => ['name' => '平台审核', 'actor' => 'P', 'ports' => ['pass', 'reject', 'return', 'timeout'], 'required' => ['pass'], 'human' => true],
        'self_check' => ['name' => '伙伴自查确认', 'actor' => 'E', 'ports' => ['next'], 'required' => ['next'], 'human' => true],
        'payment' => ['name' => '缴费', 'actor' => 'E', 'ports' => ['paid', 'timeout'], 'required' => ['paid'], 'human' => true],
        'exam' => ['name' => '考试 / 培训', 'actor' => 'E', 'ports' => ['pass', 'fail'], 'required' => ['pass'], 'human' => true],
        'wait' => ['name' => '等待', 'actor' => 'S', 'ports' => ['next', 'timeout'], 'required' => ['next'], 'waits' => true],
        'condition' => ['name' => '条件判断', 'actor' => 'S', 'ports' => [], 'required' => []], // 端口 = 分支 id + default
        'goto' => ['name' => '退回 / 跳转', 'actor' => 'S', 'ports' => [], 'required' => []],      // 目标在 config.target
        'action' => ['name' => '自动动作', 'actor' => 'S', 'ports' => ['next'], 'required' => ['next']],
        'notify' => ['name' => '抄送 / 通知', 'actor' => 'S', 'ports' => ['next'], 'required' => ['next']],
        'subflow' => ['name' => '子流程', 'actor' => 'S', 'ports' => ['next'], 'required' => ['next'], 'reserved' => true],
    ];

    /** 可缺省出口的默认去向（引擎内置伪节点） */
    public const DEFAULT_OUT = [
        'review.reject' => '__reject__',     // 驳回 → 驳回结束
        'review.return' => '__chooser__',    // 退回 → 审核人选目标
        'review.timeout' => '__stay__',
        'payment.timeout' => '__expire__',   // 超时未付 → 申请关闭
        'exam.fail' => '__reject__',
        'wait.timeout' => '__next__',        // 等待超时 → 同 next
    ];

    /** 9 种用途（P2 §3.5） */
    public const PURPOSES = [
        'onboard' => '首次入驻', 'add_role' => '加身份', 'upgrade' => '升级', 'downgrade' => '降级', 'renew' => '续费',
        'exit' => '退出', 'reactivate' => '恢复', 'profile_change' => '资料变更', 'fragment' => '可复用片段',
    ];

    /** 改档位类用途：同一企业同时只能一个（P2 §4.1） */
    public const TIER_PURPOSES = ['upgrade', 'downgrade', 'exit'];

    /** 自动动作类型 */
    public const ACTIONS = [
        'notify' => '发消息', 'todo' => '发待办', 'emit_event' => '发事件', 'set_flag' => '设置限制标记',
        'grant_gift' => '发赠送权益', 'directory_on' => '上名录', 'directory_off' => '下名录', 'homepage_draft' => '生成主页草稿',
        'tag' => '打标签', 'activate_role' => '开通角色', 'set_plan' => '设档位', 'coupon' => '发券（预留）', 'webhook' => '调 Webhook（二期）',
    ];

    public const FEE_KINDS = ['annual_fee' => '年费', 'deposit' => '保证金', 'prepay' => '预存款', 'onboarding_fee' => '入驻费', 'other' => '其他'];

    /** 人办理的节点 */
    public static function human(string $type): bool
    {
        return (bool) (self::TYPES[$type]['human'] ?? false);
    }

    public static function actor(string $type): string
    {
        return self::TYPES[$type]['actor'] ?? 'S';
    }

    public static function isEnd(string $type): bool
    {
        return $type === 'end_pass' || $type === 'end_reject';
    }

    /** 给画布节点库用 @return list<array<string, mixed>> */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::TYPES as $k => $t) {
            $out[] = ['type' => $k, 'name' => $t['name'], 'actor' => $t['actor'], 'ports' => $t['ports'], 'required_ports' => $t['required'], 'reserved' => (bool) ($t['reserved'] ?? false)];
        }

        return $out;
    }
}
