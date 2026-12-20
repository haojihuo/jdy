<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_flows')) {
            return;
        }
        Schema::table('df_flows', function (Blueprint $table) {
            if (! Schema::hasColumn('df_flows', 'publish_status')) {
                $table->tinyInteger('publish_status')->default(0)->after('status')->comment('发布：0未发布 1已发布')->index();
            }
            if (! Schema::hasColumn('df_flows', 'publish_version')) {
                $table->unsignedInteger('publish_version')->default(0)->after('publish_status')->comment('发布版本号，每次成功发布+1');
            }
            if (! Schema::hasColumn('df_flows', 'published_at')) {
                $table->dateTime('published_at')->nullable()->after('publish_version')->comment('最近发布时间');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('df_flows')) {
            return;
        }
        Schema::table('df_flows', function (Blueprint $table) {
            if (Schema::hasColumn('df_flows', 'published_at')) {
                $table->dropColumn('published_at');
            }
            if (Schema::hasColumn('df_flows', 'publish_version')) {
                $table->dropColumn('publish_version');
            }
            if (Schema::hasColumn('df_flows', 'publish_status')) {
                $table->dropColumn('publish_status');
            }
        });
    }
};
