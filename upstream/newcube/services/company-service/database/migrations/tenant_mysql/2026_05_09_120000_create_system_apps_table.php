<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库业务表：系统应用（名称、图标等）。
 *
 * 运行方式：由 {@see TenantMysqlMigrationService} 在对应 company_{id} 库执行。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_apps', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50)->comment('系统名称');
            $table->string('icon', 512)->nullable()->comment('图标 URL');
            $table->string('code', 64)->nullable()->comment('编码，便于检索');
            $table->timestamps();

            $table->unique('code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_apps');
    }
};
