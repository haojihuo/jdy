<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** MS2 · SelfApply：伙伴自助申请上架资格（K1 邀请制之外的入口）→ 平台审核 → 通过进 MB 的上架白名单（SellerWhitelist::add） */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mky_applications', function (Blueprint $t) {
            $t->id();
            $t->string('application_no', 32)->unique();
            $t->unsignedBigInteger('subject_id')->index();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('user_id');
            $t->string('contact_name', 64);
            $t->string('contact_phone', 32);
            $t->text('intro');
            $t->text('product_types');                            // ["APP_SYSTEM","TEMPLATE","SERVICE",…]
            $t->text('samples')->nullable();                      // 案例 / 作品链接
            $t->text('qualifications')->nullable();               // 资质附件 file_id 列表
            $t->string('status', 16)->index();                    // SUBMITTED / APPROVED / REJECTED / WITHDRAWN
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mky_applications');
    }
};
