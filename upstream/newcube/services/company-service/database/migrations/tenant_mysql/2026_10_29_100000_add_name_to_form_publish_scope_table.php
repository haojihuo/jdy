<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_publish_scope', function (Blueprint $table) {
            $table->string('name', 100)->nullable()->comment('权限块展示名称');
        });
    }

    public function down(): void
    {
        Schema::table('form_publish_scope', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }
};
