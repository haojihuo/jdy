<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Control-plane table df_flows (datafactory-service connection), not the per-company result tables.
 * Existing rows stay 0: the current graph is treated as the last published baseline.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_flows')) {
            return;
        }
        Schema::table('df_flows', function (Blueprint $table) {
            if (! Schema::hasColumn('df_flows', 'has_unpublished_changes')) {
                $table->tinyInteger('has_unpublished_changes')
                    ->default(0)
                    ->comment("\u{662f}\u{5426}\u{5b58}\u{5728}\u{672a}\u{53d1}\u{5e03}\u{4fee}\u{6539}");
            }
            if (! Schema::hasColumn('df_flows', 'draft_revision')) {
                $table->unsignedInteger('draft_revision')
                    ->default(0)
                    ->comment('Incremented on each draft save; publish rejects a newer revision');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('df_flows')) {
            return;
        }
        Schema::table('df_flows', function (Blueprint $table) {
            if (Schema::hasColumn('df_flows', 'draft_revision')) {
                $table->dropColumn('draft_revision');
            }
            if (Schema::hasColumn('df_flows', 'has_unpublished_changes')) {
                $table->dropColumn('has_unpublished_changes');
            }
        });
    }
};
