<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * F 包种子（幂等）：四个委托范围模板（P5 §3.2）+ 委托相关通知模板。
 * 通知模板只用 {title} / {content} 占位：具体文案由 DelegationService 按场景拼好传入，平台可在后台改模板或停用。
 */
class DelegationSeeder extends Seeder
{
    public function run(): void
    {
        $templates = [
            ['T1', '新建系统', ['build_new'], '服务商在沙箱里为你从零搭一个新系统，审核通过后一键发布到正式环境', ['objects' => ['publish_config' => true, 'ai_tools' => true]], 1],
            ['T2', '修改已有系统', ['modify'], '服务商在沙箱副本里修改你选定的系统；期间正式环境这些系统只能录数据、不能改结构', ['objects' => ['publish_config' => true]], 2],
            ['T3', '数据维护', ['data'], '服务商直接进入你的企业，只能在勾选的栏目里做勾选的操作，全程留痕，可按批次回滚', ['bulk_delete_confirm' => 50], 3],
            ['T4', '搭建 + 数据', ['modify', 'data'], '修改系统（沙箱）与数据维护（正式环境）一起委托', ['objects' => ['publish_config' => true], 'bulk_delete_confirm' => 50], 4],
        ];
        foreach ($templates as [$code, $name, $types, $desc, $scope, $sort]) {
            DB::table('dlg_scope_templates')->updateOrInsert(['code' => $code], [
                'name' => $name, 'description' => $desc, 'types' => json_encode($types), 'scope_json' => json_encode($scope, JSON_UNESCAPED_UNICODE),
                'enabled' => true, 'sort' => $sort, 'updated_at' => now(), 'created_at' => now(),
            ]);
        }

        $events = [
            'delegation.received' => ['inbox', 'sms'], 'delegation.accepted_by_partner' => ['inbox'], 'delegation.declined' => ['inbox'],
            'delegation.accept_expired' => ['inbox'], 'delegation.ready' => ['inbox'], 'delegation.paused' => ['inbox'],
            'delegation.terminated' => ['inbox', 'sms'], 'delegation.submitted' => ['inbox'], 'delegation.approved' => ['inbox'],
            'delegation.rejected' => ['inbox'], 'delegation.published' => ['inbox'], 'delegation.publish_failed' => ['inbox'],
            'delegation.rolled_back' => ['inbox'], 'delegation.overdue' => ['inbox'], 'delegation.first_enter_overdue' => ['inbox'],
            'delegation.terminate_requested' => ['inbox'], 'delegation.ai_payer_changed' => ['inbox'],
        ];
        foreach ($events as $event => $channels) {
            if (! DB::table('pt_notify_templates')->where('event', $event)->exists()) {
                DB::table('pt_notify_templates')->insert(['event' => $event, 'title' => '{title}', 'content' => '{content}', 'link' => null,
                    'channels' => json_encode($channels), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
