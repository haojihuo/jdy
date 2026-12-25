<?php

namespace App\Billing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 新增文件（G7 2026-12-19，缺口第 10 项「不发通知」）：企业级的费用提醒（点数快用完 / 用完、套餐快到期 / 宽限期、
 * 余额不足、自动续点 / 自动续费没成功……）第一次记下时，同时给企业管理员（企业主 + 超级管理员）发站内信，点开到费用中心。
 *
 * 由 AlertService::raise 在「新记了一条」（dedupe_key 第一次出现）时调用，所以同一件事只发一次。
 * 等外层事务提交后再发；在网页请求里则放到响应发出以后。发不出去只记日志，不影响扣费 / 记账。平台级告警（company_id 为空）不发。
 */
final class AlertNotifier
{
    /** 沙箱企业没有真人管理员，不发站内信（提醒照样记账）。查不到按「不是」：不能丢了真客户的提醒 */
    private static function isSandbox(int $companyId): bool
    {
        try {
            return DB::table('sandbox_companies')->where('sandbox_company_id', $companyId)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    public static function raised(int $companyId, string $level, string $type, string $title, ?string $message, ?string $dedupeKey): void
    {
        if ($companyId <= 0 || self::isSandbox($companyId)) {
            return;
        }
        $key = 'billing:'.$companyId.':'.($dedupeKey !== null && $dedupeKey !== '' ? $dedupeKey : $type.':'.now()->format('YmdHis'));
        $content = trim(($message ?? '').' 详情和处理办法请到「费用中心」查看。');
        $lvl = in_array(strtoupper($level), ['WARN', 'CRITICAL'], true) ? 'important' : 'normal';
        $send = static function () use ($companyId, $title, $content, $key, $lvl): void {
            try {
                Jdy2Notify::send($companyId, [], true, $title, $content, '/plan-center', $key, '费用中心', $lvl);
            } catch (Throwable $e) {
                Log::warning('billing.alert.notify_failed', ['company_id' => $companyId, 'error' => class_basename($e)]);
            }
        };
        try {
            DB::afterCommit(static function () use ($send): void {
                if (app()->runningInConsole()) {
                    $send();
                } else {
                    app()->terminating($send);
                }
            });
        } catch (Throwable $e) {
            Log::warning('billing.alert.notify_failed', ['company_id' => $companyId, 'error' => class_basename($e)]);
        }
    }
}
