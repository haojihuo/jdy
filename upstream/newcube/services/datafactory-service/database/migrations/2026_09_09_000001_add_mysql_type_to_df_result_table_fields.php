<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_result_table_fields') || Schema::hasColumn('df_result_table_fields', 'mysql_type')) {
            return;
        }
        Schema::table('df_result_table_fields', function (Blueprint $table): void {
            $table->string('mysql_type', 64)->nullable()->after('field_type')
                ->comment('physical mysql type e.g. varchar(255)');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('df_result_table_fields') || ! Schema::hasColumn('df_result_table_fields', 'mysql_type')) {
            return;
        }
        Schema::table('df_result_table_fields', function (Blueprint $table): void {
            $table->dropColumn('mysql_type');
        });
    }
};
