<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ??????????????????basic-settings_qr-code ? perm_key=qrCodeSettings??
 *
 * ? Database\\Seeders\\PlatformMenuTemplateSeeder ????????? migrate ???????? seed?
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_menu_template')) {
            return;
        }

        $parentId = DB::table('platform_menu_template')
            ->where('route_key', 'basic-settings')
            ->value('id');

        if ($parentId === null) {
            return;
        }

        $now = now();
        $payload = [
            'parent_id' => (int) $parentId,
            'title' => '?????',
            'i18n_key' => 'route.basic-settings_qr-code',
            'icon' => 'mdi:qrcode',
            'sort_order' => 50,
            'menu_type' => 'sidebar',
            'perm_key' => 'qrCodeSettings',
            'domain' => 'basic',
            'visibility_rule' => 'by_admin_perm',
            'ui_placement' => 'sidebar',
            'assignable_to_employee' => 0,
            'audience' => 'all',
            'status' => 1,
            'updated_at' => $now,
        ];

        $exists = DB::table('platform_menu_template')
            ->where('route_key', 'basic-settings_qr-code')
            ->exists();

        if ($exists) {
            DB::table('platform_menu_template')
                ->where('route_key', 'basic-settings_qr-code')
                ->update($payload);

            return;
        }

        DB::table('platform_menu_template')->insert(array_merge($payload, [
            'route_key' => 'basic-settings_qr-code',
            'created_at' => $now,
        ]));
    }

    public function down(): void
    {
        if (! Schema::hasTable('platform_menu_template')) {
            return;
        }

        DB::table('platform_menu_template')
            ->where('route_key', 'basic-settings_qr-code')
            ->delete();
    }
};
