<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 平台素材库（契约 product/50）：图片与轮播套装。只加表，不改别人的表。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_library_items', function (Blueprint $t): void {
            $t->string('id', 64)->primary();                 // 清单里的 id，定了不改
            $t->string('style', 24);
            $t->string('style_title', 40);
            $t->string('name', 80);
            $t->string('kind', 8);                           // banner / slide
            $t->string('text', 8);                           // light（白字）/ dark（深色字）
            $t->string('align', 8)->default('left');
            $t->unsignedTinyInteger('overlay')->default(35);
            $t->json('colors');
            $t->string('color_tags', 120)->default('|');     // |blue|cyan|（筛选用）
            $t->string('industry_tags', 200)->default('|');  // |通用|制造|
            $t->string('alt', 80);
            $t->json('files');                               // {pc|m|thumb: {file, bytes}}
            $t->json('source');                              // 来源与许可
            $t->string('status', 12)->default('listed');     // listed / retired
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
            $t->index(['status', 'style', 'sort']);
        });

        Schema::create('site_library_sets', function (Blueprint $t): void {
            $t->string('id', 64)->primary();
            $t->string('style', 24);
            $t->string('style_title', 40);
            $t->string('name', 80);
            $t->json('items');                               // [item id…]
            $t->string('text', 8);                           // light / dark / mixed
            $t->string('color_tags', 120)->default('|');
            $t->string('industry_tags', 200)->default('|');
            $t->unsignedSmallInteger('height')->default(520);
            $t->unsignedTinyInteger('interval')->default(5);
            $t->string('status', 12)->default('listed');
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
            $t->index(['status', 'style', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_library_sets');
        Schema::dropIfExists('site_library_items');
    }
};
