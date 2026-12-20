<?php

use Illuminate\Database\Migrations\Migration;
use Jdy2\OpsClient\LaunchConfigStore;

/** 上线准备（product/32 C1）：发信邮箱、演练用测试企业的存放 */
return new class extends Migration
{
    public function up(): void
    {
        LaunchConfigStore::createTables();
    }

    public function down(): void
    {
        LaunchConfigStore::dropTables();
    }
};
