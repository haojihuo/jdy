<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 认证档案 credit_code 全局唯一：同一统一社会信用代码不可被多家企业占用。
 *
 * 若历史存在重复，保留 id 最小的一条，其余置空后再加唯一索引（需人工复核）。
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('company_cert_profiles')
            ->where('credit_code', '')
            ->update(['credit_code' => null]);

        DB::table('company_cert_profiles')
            ->whereNotNull('credit_code')
            ->update(['credit_code' => DB::raw('UPPER(credit_code)')]);

        $duplicateCodes = DB::table('company_cert_profiles')
            ->select('credit_code')
            ->whereNotNull('credit_code')
            ->groupBy('credit_code')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('credit_code');

        foreach ($duplicateCodes as $code) {
            $ids = DB::table('company_cert_profiles')
                ->where('credit_code', $code)
                ->orderBy('id')
                ->pluck('id');

            $ids->shift();
            if ($ids->isEmpty()) {
                continue;
            }

            DB::table('company_cert_profiles')
                ->whereIn('id', $ids->all())
                ->update(['credit_code' => null]);
        }

        Schema::table('company_cert_profiles', function (Blueprint $table) {
            $table->dropIndex('idx_company_cert_profiles_credit_code');
            $table->unique('credit_code', 'uk_company_cert_profiles_credit_code');
        });
    }

    public function down(): void
    {
        Schema::table('company_cert_profiles', function (Blueprint $table) {
            $table->dropUnique('uk_company_cert_profiles_credit_code');
            $table->index('credit_code', 'idx_company_cert_profiles_credit_code');
        });
    }
};
