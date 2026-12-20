<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->timestamp('suspended_at')
                ->nullable()
                ->after('status')
                ->comment("\u{5173}\u{505c}\u{65f6}\u{95f4}");
            $table->string('suspended_reason', 500)
                ->nullable()
                ->after('suspended_at')
                ->comment("\u{5173}\u{505c}\u{539f}\u{56e0}");
            $table->timestamp('cancelled_at')
                ->nullable()
                ->after('suspended_reason')
                ->comment("\u{6ce8}\u{9500}\u{65f6}\u{95f4}");
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['suspended_at', 'suspended_reason', 'cancelled_at']);
        });
    }
};
