<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 考试模式：提交时按发布版标准答案判分，score 便于排序 / 统计，exam_result 存逐题得分
        Schema::table('survey_responses', function (Blueprint $table) {
            $table->decimal('score', 8, 1)->nullable()->after('others');
            $table->json('exam_result')->nullable()->after('score');   // { qid: { score, max, status } }
            $table->boolean('timed_out')->default(false)->after('exam_result');
        });
    }

    public function down(): void
    {
        Schema::table('survey_responses', function (Blueprint $table) {
            $table->dropColumn(['score', 'exam_result', 'timed_out']);
        });
    }
};
