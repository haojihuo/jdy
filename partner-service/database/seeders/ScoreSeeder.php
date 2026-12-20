<?php

namespace Database\Seeders;

use App\Modules\Score\Support\Defaults;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E 包种子（幂等：只补缺，不覆盖平台改过的配置）：
 *  - 设置：只写 shadow_started_at（影子期起点 = 首次部署时刻；其余设置走 Defaults，平台第一次保存时才落库）；
 *  - 评分模型：'*' 通用 + 每个已有角色类型一套（SW_SP→软件、CHANNEL→渠道、HW_SP→硬件，其他按软件），各 v1 ACTIVE；
 *  - 处罚规则（全部 CONFIRM，Z9）、标签定义。
 */
class ScoreSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('ps_settings')) {
            return;
        }
        if (! DB::table('ps_settings')->where('key', 'shadow_started_at')->exists()) {
            DB::table('ps_settings')->insert(['key' => 'shadow_started_at', 'value' => json_encode(now()->toIso8601String()), 'updated_at' => now()]);
        }

        $roles = ['*' => 'SW'];
        if (Schema::hasTable('pt_role_types')) {
            foreach (DB::table('pt_role_types')->pluck('code') as $code) {
                $roles[(string) $code] = match ((string) $code) {
                    'CHANNEL' => 'CHANNEL',
                    'HW_SP' => 'HW',
                    default => 'SW',
                };
            }
        }
        foreach ($roles as $code => $variant) {
            if (DB::table('ps_models')->where('role_type_code', $code)->exists()) {
                continue;
            }
            $id = DB::table('ps_models')->insertGetId([
                'role_type_code' => $code, 'version' => 1, 'status' => 'ACTIVE', 'config' => json_encode(Defaults::modelConfig($variant), JSON_UNESCAPED_UNICODE),
                'effective_at' => now(), 'immediate' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (Defaults::eventTypes() as $e) {
                DB::table('ps_event_types')->insert(['model_id' => $id] + $e);
            }
        }
        // 已有模型补新加的事件类型（例如后来加的 CONTACT_LEAK），不改已有行
        foreach (DB::table('ps_models')->whereIn('status', ['ACTIVE', 'DRAFT', 'SCHEDULED'])->pluck('id') as $mid) {
            $have = DB::table('ps_event_types')->where('model_id', $mid)->pluck('code')->all();
            foreach (Defaults::eventTypes() as $e) {
                if (! in_array($e['code'], $have, true)) {
                    DB::table('ps_event_types')->insert(['model_id' => $mid] + $e);
                }
            }
        }

        foreach (Defaults::penaltyRules() as $r) {
            if (DB::table('ps_penalty_rules')->where('code', $r['code'])->exists()) {
                continue;
            }
            DB::table('ps_penalty_rules')->insert(['trigger' => json_encode($r['trigger'], JSON_UNESCAPED_UNICODE)] + $r + ['created_at' => now(), 'updated_at' => now()]);
        }
        foreach (Defaults::tagDefs() as $t) {
            if (DB::table('ps_tag_defs')->where('code', $t['code'])->exists()) {
                continue;
            }
            DB::table('ps_tag_defs')->insert(['rule' => json_encode($t['rule'], JSON_UNESCAPED_UNICODE), 'roles' => null, 'enabled' => true,
                'created_at' => now(), 'updated_at' => now()] + $t);
        }
    }
}
