<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 已删除、在留底的系统（契约 product/60 §2.3）：它们的附件不计入企业空间占用。只加表；回退代码时不用回退。 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('jdy2_trashed_systems')) {
            Schema::create('jdy2_trashed_systems', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id');
                $t->unsignedBigInteger('system_id');
                $t->timestamps();
                $t->unique(['company_id', 'system_id'], 'uk_jdy2_trashed_systems');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_trashed_systems');
    }
};
