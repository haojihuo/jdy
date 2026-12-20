<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 为 companies 表增加租户建库状态字段。
     *
     * 字段用途：
     * - provision_status : pending|creating|ready|failed
     * - mysql_database   : 记录租户 MySQL 库名
     * - mongodb_database : 记录租户 MongoDB 库名
     * - provision_error  : 失败时记录错误信息，便于排障
     * - provisioned_at   : 首次成功建库时间
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('provision_status', 16)->default('pending')->after('address');
            $table->string('mysql_database', 128)->nullable()->after('provision_status');
            $table->string('mongodb_database', 128)->nullable()->after('mysql_database');
            $table->text('provision_error')->nullable()->after('mongodb_database');
            $table->timestamp('provisioned_at')->nullable()->after('provision_error');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn([
                'provision_status',
                'mysql_database',
                'mongodb_database',
                'provision_error',
                'provisioned_at',
            ]);
        });
    }
};

