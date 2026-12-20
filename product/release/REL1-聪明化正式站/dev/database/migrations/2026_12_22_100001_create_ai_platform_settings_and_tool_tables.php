<?php

use App\Tools\Binding\ToolAutoBinder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 平台后台第三波 Y4（契约 product/24；A4 C7 / C8）。只建新表，不动旧表；hasTable 保护，重跑安全。
 *
 *  ai_platform_settings        AI 额度 / 限流 / SSE 的平台库配置（C7）。没有行 = 用 env（config/deepseek.php）默认值。
 *  ai_tool_templates           小工具平台模板（C8）。19 个内置 JSON 作种子（follow_builtin=1：未改版时跟随发版的 JSON）。
 *  ai_tool_template_versions   模板每次保存的快照（改版 / 下架 / 恢复 / 恢复内置都留一版）。
 *  ai_tool_bind_rules          字段阶段自动绑定规则（C8）。ToolAutoBinder::RULES 作种子；表里一行都没有时代码回落常量。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_platform_settings')) {
            Schema::create('ai_platform_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 64)->unique()->comment('设置项（AiSettingsRegistry 登记的键）');
                $table->string('value', 64)->comment('数值的字符串形式；读出时按登记类型解析并再校验上下限');
                $table->string('reason', 500)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->string('updated_by_name', 64)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ai_tool_templates')) {
            Schema::create('ai_tool_templates', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 64)->unique();
                $table->string('name', 64);
                $table->string('description', 500)->default('');
                $table->string('icon', 64)->default('MagicStick');
                $table->string('category', 32)->default('custom');
                $table->string('level', 8)->default('L1');
                $table->json('scenes')->nullable();
                $table->integer('sort_order')->default(100);
                $table->json('definition');
                $table->string('origin', 16)->default('platform')->comment('builtin = 内置 JSON 种子；platform = 平台新增');
                $table->boolean('follow_builtin')->default(false)->comment('1 = 内容跟随代码里的内置 JSON（未改版）');
                $table->string('status', 16)->default('active')->comment('active / retired（下架）');
                $table->unsignedInteger('version')->default(1);
                $table->string('note', 500)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['status', 'sort_order']);
            });
        }

        if (! Schema::hasTable('ai_tool_template_versions')) {
            Schema::create('ai_tool_template_versions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('template_id');
                $table->unsignedInteger('version');
                $table->string('action', 32)->comment('seed / create / revise / retire / restore / reset_builtin');
                $table->json('snapshot');
                $table->string('reason', 500)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->string('created_by_name', 64)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['template_id', 'id']);
            });
        }

        if (! Schema::hasTable('ai_tool_bind_rules')) {
            Schema::create('ai_tool_bind_rules', function (Blueprint $table): void {
                $table->id();
                $table->json('keywords')->comment('表单名关键词（包含即命中）');
                $table->string('template_key', 64);
                $table->json('field_types')->nullable()->comment('挂到第一个这些类型的字段；NULL = 图片字段');
                $table->integer('priority')->default(100)->comment('小的先匹配');
                $table->boolean('is_active')->default(true);
                $table->string('note', 200)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['is_active', 'priority']);
            });
        }

        $this->seedTemplates();
        $this->seedBindRules();
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_tool_bind_rules');
        Schema::dropIfExists('ai_tool_template_versions');
        Schema::dropIfExists('ai_tool_templates');
        Schema::dropIfExists('ai_platform_settings');
    }

    /** 内置 JSON → ai_tool_templates（已有同 key 的行不动） */
    private function seedTemplates(): void
    {
        $now = now();
        foreach (glob(app_path('Tools/Templates').'/*.json') ?: [] as $file) {
            $raw = json_decode((string) file_get_contents($file), true);
            if (! is_array($raw) || ! is_string($raw['key'] ?? null) || ! is_array($raw['definition'] ?? null)) {
                continue;
            }
            if (DB::table('ai_tool_templates')->where('key', $raw['key'])->exists()) {
                continue;
            }
            $row = [
                'key' => $raw['key'],
                'name' => mb_substr((string) ($raw['name'] ?? $raw['key']), 0, 64),
                'description' => mb_substr((string) ($raw['description'] ?? ''), 0, 500),
                'icon' => (string) ($raw['icon'] ?? 'MagicStick'),
                'category' => (string) ($raw['category'] ?? 'custom'),
                'level' => (string) ($raw['level'] ?? 'L1'),
                'scenes' => json_encode(array_values(array_filter((array) ($raw['scenes'] ?? []), 'is_string')), JSON_UNESCAPED_UNICODE),
                'sort_order' => (int) ($raw['order'] ?? 100),
                'definition' => json_encode($raw['definition'], JSON_UNESCAPED_UNICODE),
                'origin' => 'builtin',
                'follow_builtin' => true,
                'status' => 'active',
                'version' => 1,
                'note' => '内置模板种子',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $id = DB::table('ai_tool_templates')->insertGetId($row);
            DB::table('ai_tool_template_versions')->insert([
                'template_id' => $id,
                'version' => 1,
                'action' => 'seed',
                'snapshot' => json_encode(array_diff_key($row, array_flip(['created_at', 'updated_at'])), JSON_UNESCAPED_UNICODE),
                'reason' => '内置模板种子',
                'created_at' => $now,
            ]);
        }
    }

    /** ToolAutoBinder::RULES → ai_tool_bind_rules（表里已有任何行就不种，避免重复） */
    private function seedBindRules(): void
    {
        if (DB::table('ai_tool_bind_rules')->exists()) {
            return;
        }
        $now = now();
        foreach (ToolAutoBinder::RULES as $i => $rule) {
            DB::table('ai_tool_bind_rules')->insert([
                'keywords' => json_encode(array_values($rule['keywords']), JSON_UNESCAPED_UNICODE),
                'template_key' => $rule['template'],
                'field_types' => null,
                'priority' => ($i + 1) * 10,
                'is_active' => true,
                'note' => '内置规则种子',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
