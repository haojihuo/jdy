<?php

use Illuminate\Database\Migrations\Migration;

/**
 * 外部数据源开关 f_df_external（连接外部数据库、上传文件建数据集）：免费版关，其余各档开。
 * 建法和 add_store_usage_meters 完全一样（所有版本 × 模板号都写、已有的不动、先不拦），直接再跑一遍它的 up()：
 * 前一个迁移跑过的环境只会补上这一项，没跑过的什么都不做。
 */
return new class extends Migration
{
    public function up(): void
    {
        (require __DIR__.'/2026_12_30_000001_add_store_usage_meters.php')->up();
    }

    public function down(): void {}
};
