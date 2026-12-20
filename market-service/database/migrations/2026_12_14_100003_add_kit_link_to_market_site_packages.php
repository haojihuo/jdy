<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Q1 · 与 Q2 Partner Kit 对齐（Q2-包格式 §1 最终键名、§7.2 status、§7.3 submit）：
 *   seq             该素材（伙伴 + kind + item_key）的提交序号 n；site_key = installed_key（pk<pid>_<key>_<n> / pk<pid>-<key>-<n>）
 *   kit_version_id  Q2 的版本 id（经 Q2 工作台提交的才有）；审核结果按它回写 Q2
 *   kit_status …    待回写 Q2 的状态（review / listed / rejected / offline）与回写结果（失败由 market:site-items-kit-sync 重试）
 * 已有数据：服务商包的旧键 p<pid>_<key> / p<pid>-<key> 按版本先后补 seq 并改写成新键（平台官方键不变）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mks_site_packages', function (Blueprint $t) {
            $t->unsignedInteger('seq')->default(0);
            $t->unsignedBigInteger('kit_version_id')->nullable()->unique();
            $t->string('kit_status', 12)->nullable();
            $t->text('kit_extra')->nullable();
            $t->unsignedInteger('kit_tries')->default(0);
            $t->string('kit_error', 300)->nullable();
            $t->timestamp('kit_synced_at')->nullable();
        });
        $seq = [];
        foreach (DB::table('mks_site_packages')->where('owner_partner_id', '>', 0)->orderBy('version_id')->get(['id', 'owner_partner_id', 'kind', 'item_key']) as $r) {
            $g = $r->owner_partner_id.'|'.$r->kind.'|'.$r->item_key;
            $n = $seq[$g] = ($seq[$g] ?? 0) + 1;
            $key = $r->kind === 'theme' ? 'pk'.$r->owner_partner_id.'-'.$r->item_key.'-'.$n : 'pk'.$r->owner_partner_id.'_'.str_replace('-', '_', $r->item_key).'_'.$n;
            DB::table('mks_site_packages')->where('id', $r->id)->update(['seq' => $n, 'site_key' => $key]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('mks_site_packages')->where('owner_partner_id', '>', 0)->get(['id', 'owner_partner_id', 'kind', 'item_key']) as $r) {
            $key = $r->kind === 'theme' ? 'p'.$r->owner_partner_id.'-'.$r->item_key : 'p'.$r->owner_partner_id.'_'.str_replace('-', '_', $r->item_key);
            DB::table('mks_site_packages')->where('id', $r->id)->update(['site_key' => $key]);
        }
        Schema::table('mks_site_packages', function (Blueprint $t) {
            $t->dropUnique(['kit_version_id']);
            $t->dropColumn(['seq', 'kit_version_id', 'kit_status', 'kit_extra', 'kit_tries', 'kit_error', 'kit_synced_at']);
        });
    }
};
