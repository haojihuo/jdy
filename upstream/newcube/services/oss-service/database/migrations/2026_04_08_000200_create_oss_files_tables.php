<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oss_files', function (Blueprint $table) {
            $table->id()->comment('文件记录主键');
            $table->unsignedBigInteger('enterprise_id')->comment('企业ID（租户隔离键）');
            $table->string('biz_domain', 64)->nullable()->comment('业务域标识，例如 forms/orders');
            $table->string('biz_id', 64)->nullable()->comment('业务对象ID');
            $table->string('driver', 16)->default('local')->comment('存储驱动：local/object');
            $table->string('bucket', 128)->nullable()->comment('存储桶或磁盘名');
            $table->string('object_key', 1024)->comment('对象存储路径键');
            $table->string('origin_filename', 255)->comment('原始文件名');
            $table->string('mime_type', 128)->default('application/octet-stream')->comment('MIME类型');
            $table->unsignedBigInteger('size')->default(0)->comment('文件大小（字节）');
            $table->string('checksum', 128)->nullable()->comment('文件摘要（如SHA256）');
            $table->string('visibility', 16)->default('private')->comment('可见性：private/public');
            $table->string('status', 16)->default('active')->comment('状态：active/deleted/purged');
            $table->timestamp('recycle_at')->nullable()->comment('进入回收站时间');
            $table->timestamp('purged_at')->nullable()->comment('物理删除完成时间');
            $table->unsignedBigInteger('created_by')->nullable()->comment('创建人用户ID');
            $table->unsignedBigInteger('updated_by')->nullable()->comment('最后更新人用户ID');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['enterprise_id', 'biz_domain', 'biz_id'], 'idx_oss_files_biz');
            $table->index(['enterprise_id', 'status', 'recycle_at'], 'idx_oss_files_recycle');
            $table->index(['checksum', 'size'], 'idx_oss_files_checksum_size');
        });

        Schema::create('oss_file_variants', function (Blueprint $table) {
            $table->id()->comment('变体记录主键');
            $table->foreignId('file_id')->constrained('oss_files')->cascadeOnDelete()->comment('主文件ID');
            $table->string('variant_code', 64)->comment('变体标识，如 thumb_200');
            $table->string('driver', 16)->default('local')->comment('变体存储驱动：local/object');
            $table->string('bucket', 128)->nullable()->comment('变体存储桶或磁盘名');
            $table->string('object_key', 1024)->comment('变体对象路径键');
            $table->string('mime_type', 128)->nullable()->comment('变体MIME类型');
            $table->unsignedBigInteger('size')->default(0)->comment('变体大小（字节）');
            $table->unsignedInteger('width')->nullable()->comment('变体宽度（像素）');
            $table->unsignedInteger('height')->nullable()->comment('变体高度（像素）');
            $table->timestamp('created_at')->nullable()->comment('变体生成时间');

            $table->unique(['file_id', 'variant_code'], 'uniq_oss_file_variant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oss_file_variants');
        Schema::dropIfExists('oss_files');
    }
};
