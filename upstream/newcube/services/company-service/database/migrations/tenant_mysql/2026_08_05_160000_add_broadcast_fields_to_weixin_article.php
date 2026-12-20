<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant DB: broadcast status for weixin_article (message mass send).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weixin_article', function (Blueprint $table) {
            if (! Schema::hasColumn('weixin_article', 'broadcast_status')) {
                $table->string('broadcast_status', 16)->nullable()->after('sort_no')
                    ->comment("\u{7fa4}\u{53d1}\u{72b6}\u{6001} draft/processing/success/failed");
            }
            if (! Schema::hasColumn('weixin_article', 'broadcast_msg_id')) {
                $table->string('broadcast_msg_id', 64)->nullable()->after('broadcast_status')
                    ->comment("\u{5fae}\u{4fe1}\u{7fa4}\u{53d1} msg_id");
            }
            if (! Schema::hasColumn('weixin_article', 'broadcast_error')) {
                $table->string('broadcast_error', 512)->nullable()->after('broadcast_msg_id')
                    ->comment("\u{7fa4}\u{53d1}\u{5931}\u{8d25}\u{539f}\u{56e0}");
            }
            if (! Schema::hasColumn('weixin_article', 'broadcast_at')) {
                $table->timestamp('broadcast_at')->nullable()->after('broadcast_error')
                    ->comment("\u{7fa4}\u{53d1}\u{65f6}\u{95f4}");
            }
        });
    }

    public function down(): void
    {
        Schema::table('weixin_article', function (Blueprint $table) {
            foreach (['broadcast_at', 'broadcast_error', 'broadcast_msg_id', 'broadcast_status'] as $col) {
                if (Schema::hasColumn('weixin_article', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
