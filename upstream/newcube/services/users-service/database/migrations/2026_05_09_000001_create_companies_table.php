<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 255);
            $table->timestamps();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->comment('公司主数据表（id 与 user_companies.company_id 对应）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('companies');
    }
};
