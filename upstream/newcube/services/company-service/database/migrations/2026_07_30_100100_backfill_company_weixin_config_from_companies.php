<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copy legacy companies.wechat_* into company_weixin_config (idempotent).
 * Does NOT drop companies columns (kept until users-service switches to internal API).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('company_weixin_config') || ! Schema::hasTable('companies')) {
            return;
        }

        if (! Schema::hasColumn('companies', 'wechat_appid')) {
            return;
        }

        $now = now();

        $rows = DB::table('companies')
            ->select(['id', 'wechat_appid', 'wechat_appsecret', 'wechat_token'])
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $companyId = (int) $row->id;
            if ($companyId <= 0) {
                continue;
            }

            $exists = DB::table('company_weixin_config')
                ->where('company_id', $companyId)
                ->exists();

            if ($exists) {
                continue;
            }

            $appid = is_string($row->wechat_appid ?? null) ? trim((string) $row->wechat_appid) : '';
            $secret = is_string($row->wechat_appsecret ?? null) ? trim((string) $row->wechat_appsecret) : '';
            $token = is_string($row->wechat_token ?? null) ? trim((string) $row->wechat_token) : '';

            // Skip empty rows to avoid noise; config API will create on first save.
            if ($appid === '' && $secret === '' && $token === '') {
                continue;
            }

            DB::table('company_weixin_config')->insert([
                'company_id' => $companyId,
                'appid' => $appid !== '' ? $appid : null,
                'appsecret' => $secret !== '' ? $secret : null,
                'token' => $token !== '' ? $token : null,
                'msg_template_id' => null,
                'enable_visitor' => 0,
                'enable_cube' => 0,
                'address' => null,
                'lng' => null,
                'lat' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Data migration � no destructive reverse (would risk wiping newer config fields).
    }
};
