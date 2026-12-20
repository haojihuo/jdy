<?php

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Update weixin_inbound_message column/table comments to Chinese (existing tenant DBs).
 *
 * Note: early tenants may have recorded this migration while ALTERs were skipped
 * (e.g. driver=mariadb). See 2026_07_30_110200 for a follow-up fix.
 */
return new class extends Migration
{
    public function up(): void
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        if (! Schema::connection($conn)->hasTable('weixin_inbound_message')) {
            return;
        }

        $driver = Schema::connection($conn)->getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $this->applyChineseComments($conn);
    }

    public function down(): void
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        if (! Schema::connection($conn)->hasTable('weixin_inbound_message')) {
            return;
        }

        $driver = Schema::connection($conn)->getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` COMMENT = 'WeChat OA inbound messages'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT ''");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `openid` varchar(128) NOT NULL COMMENT 'Source user openid'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `nickname` varchar(64) NULL COMMENT 'User nickname'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `avatar_url` varchar(512) NULL COMMENT 'User avatar URL'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `msg_type` varchar(32) NOT NULL COMMENT 'text/image/event/...'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `content` text NULL COMMENT 'Message text / display content'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `event_key` varchar(128) NULL COMMENT 'Event KEY'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `wechat_msg_id` varchar(64) NULL COMMENT 'WeChat MsgId (dedupe)'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `raw_payload` mediumtext NULL COMMENT 'Raw callback XML/JSON'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `replied` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Auto-replied flag'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `received_at` datetime NOT NULL COMMENT 'Received at'");
        DB::connection($conn)->statement('ALTER TABLE `weixin_inbound_message` MODIFY `created_at` timestamp NULL DEFAULT NULL');
        DB::connection($conn)->statement('ALTER TABLE `weixin_inbound_message` MODIFY `updated_at` timestamp NULL DEFAULT NULL');
    }

    private function applyChineseComments(string $conn): void
    {
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` COMMENT = '\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7}\u{5165}\u{7ad9}\u{6d88}\u{606f}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '\u{4e3b}\u{952e}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `openid` varchar(128) NOT NULL COMMENT '\u{6765}\u{6e90}\u{7528}\u{6237} openid'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `nickname` varchar(64) NULL COMMENT '\u{7528}\u{6237}\u{6635}\u{79f0}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `avatar_url` varchar(512) NULL COMMENT '\u{7528}\u{6237}\u{5934}\u{50cf} URL'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `msg_type` varchar(32) NOT NULL COMMENT '\u{6d88}\u{606f}\u{7c7b}\u{578b}\u{ff08}text/image/event \u{7b49}\u{ff09}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `content` text NULL COMMENT '\u{6d88}\u{606f}\u{5185}\u{5bb9}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `event_key` varchar(128) NULL COMMENT '\u{4e8b}\u{4ef6} KEY'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `wechat_msg_id` varchar(64) NULL COMMENT '\u{5fae}\u{4fe1}\u{6d88}\u{606f} ID\u{ff08}\u{53bb}\u{91cd}\u{ff09}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `raw_payload` mediumtext NULL COMMENT '\u{539f}\u{59cb}\u{56de}\u{8c03}\u{62a5}\u{6587}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `replied` tinyint(1) NOT NULL DEFAULT 0 COMMENT '\u{662f}\u{5426}\u{5df2}\u{81ea}\u{52a8}\u{56de}\u{590d}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `received_at` datetime NOT NULL COMMENT '\u{63a5}\u{6536}\u{65f6}\u{95f4}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `created_at` timestamp NULL DEFAULT NULL COMMENT '\u{521b}\u{5efa}\u{65f6}\u{95f4}'");
        DB::connection($conn)->statement("ALTER TABLE `weixin_inbound_message` MODIFY `updated_at` timestamp NULL DEFAULT NULL COMMENT '\u{66f4}\u{65b0}\u{65f6}\u{95f4}'");
    }
};
