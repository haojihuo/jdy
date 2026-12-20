<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 企业认证：当前已生效的认证档案（与 companies 1:1）。
     *
     * 企业名称不存本表，展示时关联 companies.name。
     */
    public function up(): void
    {
        Schema::create('company_cert_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID（companies.id）');
            $table->string('credit_code', 32)->nullable()->comment('统一社会信用代码');
            $table->unsignedBigInteger('license_file_id')->nullable()->comment('营业执照 OSS 文件 ID');
            $table->string('enterprise_type', 32)->nullable()->comment('企业类型（执照）');
            $table->unsignedInteger('employee_count')->default(0)->comment('企业人数');
            $table->text('business_scope')->nullable()->comment('经营范围');
            $table->date('register_date')->nullable()->comment('注册日期');
            $table->string('industry', 255)->nullable()->comment('所属行业');
            $table->string('register_address', 512)->nullable()->comment('注册地址');
            $table->string('area', 128)->nullable()->comment('所属区域');
            $table->string('detail_address', 255)->nullable()->comment('详细地址');
            $table->string('legal_phone', 32)->nullable()->comment('法人手机号');
            $table->string('coordinate', 64)->nullable()->comment('坐标（lng,lat）');
            $table->string('cert_source', 16)->nullable()->comment('最近生效来源：manual|recognized');
            $table->timestamp('certified_at')->nullable()->comment('首次认证通过时间');
            $table->timestamps();

            $table->unique('company_id', 'uk_company_cert_profiles_company_id');
            $table->index('credit_code', 'idx_company_cert_profiles_credit_code');
        });

        Schema::table('company_cert_profiles', function (Blueprint $table) {
            $table->comment('企业认证信息');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_cert_profiles');
    }
};
