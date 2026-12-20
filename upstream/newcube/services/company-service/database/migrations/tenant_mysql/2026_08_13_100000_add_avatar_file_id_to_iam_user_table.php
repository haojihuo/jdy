<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iam_user', function (Blueprint $table) {
            $table->unsignedBigInteger('avatar_file_id')
                ->nullable()
                ->after('display_name')
                ->comment("\u{5934}\u{50CF} OSS \u{6587}\u{4EF6}ID\u{FF0C}\u{5173}\u{8054} oss_files.id");
        });
    }

    public function down(): void
    {
        Schema::table('iam_user', function (Blueprint $table) {
            $table->dropColumn('avatar_file_id');
        });
    }
};
