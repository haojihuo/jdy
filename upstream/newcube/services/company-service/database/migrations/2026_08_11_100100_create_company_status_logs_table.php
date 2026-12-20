<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_status_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment("\u{4f01}\u{4e1a}ID");
            $table->string('from_status', 16)->comment("\u{53d8}\u{66f4}\u{524d}\u{72b6}\u{6001}");
            $table->string('to_status', 16)->comment("\u{53d8}\u{66f4}\u{540e}\u{72b6}\u{6001}");
            $table->string('reason_type', 32)->nullable()->comment("\u{539f}\u{56e0}\u{7c7b}\u{578b}: violation/overdue/other");
            $table->string('reason', 500)->nullable()->comment("\u{8be6}\u{7ec6}\u{539f}\u{56e0}");
            $table->unsignedBigInteger('operator_id')->nullable()->comment("\u{64cd}\u{4f5c}\u{4eba}ID");
            $table->string('operator_name', 64)->nullable()->comment("\u{64cd}\u{4f5c}\u{4eba}\u{59d3}\u{540d}");
            $table->timestamp('created_at')->useCurrent()->comment("\u{521b}\u{5efa}\u{65f6}\u{95f4}");

            $table->index('company_id', 'idx_company_id');
            $table->index('created_at', 'idx_created_at');
        });

        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE `company_status_logs` COMMENT = '\u{4f01}\u{4e1a}\u{72b6}\u{6001}\u{53d8}\u{66f4}\u{65e5}\u{5fd7}'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_status_logs');
    }
};
