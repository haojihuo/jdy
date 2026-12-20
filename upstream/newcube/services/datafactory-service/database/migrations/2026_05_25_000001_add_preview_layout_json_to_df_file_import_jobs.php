<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('df_file_import_jobs') && ! Schema::hasColumn('df_file_import_jobs', 'preview_layout_json')) {
            Schema::table('df_file_import_jobs', function (Blueprint $table) {
                $table->json('preview_layout_json')->nullable()->after('sample_rows_json')->comment('预览布局JSON（双层表头/rowspan，仅展示）');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('df_file_import_jobs') && Schema::hasColumn('df_file_import_jobs', 'preview_layout_json')) {
            Schema::table('df_file_import_jobs', function (Blueprint $table) {
                $table->dropColumn('preview_layout_json');
            });
        }
    }
};
