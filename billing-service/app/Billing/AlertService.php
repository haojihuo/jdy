<?php

namespace App\Billing;

use Illuminate\Support\Facades\DB;

/**
 * 站内提醒（企业「费用中心」概览里的未读提醒；company_id 为空的是平台级告警，平台端对账页看）。
 * dedupe_key 唯一：同一件事（某月某计量项到 80%、某天的宽限提醒、某天的对账不平）只记一次。
 *
 * billing 自己没有发短信 / 站内信的通道，「通知超管」= 这里记一条，前端在费用中心和额度角标上展示；
 * 企业级的提醒同时经 AlertNotifier 给企业管理员发站内信（G7 2026-12-19）。
 */
class AlertService
{
    /** @param array<string, mixed> $data */
    public function raise(?int $companyId, string $level, string $type, string $title, ?string $message = null, array $data = [], ?string $dedupeKey = null): bool
    {
        $now = now();

        $inserted = DB::table('alerts')->insertOrIgnore([
            'company_id' => $companyId,
            'level' => $level,
            'type' => $type,
            'title' => mb_substr($title, 0, 128),
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
            'data' => $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE),
            'dedupe_key' => $dedupeKey,
            'created_at' => $now,
            'updated_at' => $now,
        ]) > 0;
        if ($inserted && $companyId !== null && $companyId > 0) {
            // jdy2-g7: 企业级提醒第一次记下时，给企业管理员发站内信（发不出去不影响记账）
            AlertNotifier::raised($companyId, $level, $type, $title, $message, $dedupeKey);
        }

        return $inserted;
    }
}
