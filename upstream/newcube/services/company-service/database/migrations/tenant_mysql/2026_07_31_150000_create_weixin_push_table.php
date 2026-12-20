<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant DB: WeChat OA outbound push tasks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weixin_push', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->string('push_mode', 32)->comment("\u{63a8}\u{9001}\u{6a21}\u{5f0f} customer_service/template");
            $table->string('title', 64)->comment("\u{6807}\u{9898}");
            $table->string('link_url', 512)->nullable()->comment("\u{94fe}\u{63a5}\u{5730}\u{5740}");
            $table->string('image_url', 512)->nullable()->comment("\u{56fe}\u{7247} URL");
            $table->text('content')->comment("\u{6d88}\u{606f}\u{5185}\u{5bb9}");
            $table->json('target_openids')->comment("\u{76ee}\u{6807} openid \u{5217}\u{8868}");
            $table->string('status', 16)->default('pending')->comment("pending/processing/success/partial/failed");
            $table->unsignedInteger('success_count')->default(0)->comment("\u{6210}\u{529f}\u{6570}");
            $table->unsignedInteger('fail_count')->default(0)->comment("\u{5931}\u{8d25}\u{6570}");
            $table->json('result_detail')->nullable()->comment("\u{9010}\u{4eba}\u{7ed3}\u{679c}");
            $table->text('error_message')->nullable()->comment("\u{603b}\u{4f53}\u{9519}\u{8bef}");
            $table->dateTime('sent_at')->nullable()->comment("\u{53d1}\u{9001}\u{5b8c}\u{6210}\u{65f6}\u{95f4}");
            $table->timestamps();

            $table->index(['status', 'updated_at'], 'idx_weixin_push_status_updated');
            $table->index('title', 'idx_weixin_push_title');

            $table->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7}\u{6d88}\u{606f}\u{63a8}\u{9001}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weixin_push');
    }
};
