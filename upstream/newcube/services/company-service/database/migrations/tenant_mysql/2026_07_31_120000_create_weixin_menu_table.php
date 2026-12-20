<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant DB: WeChat Official Account custom menu draft.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weixin_menu', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->string('node_key', 64)->comment("\u{524d}\u{7aef}\u{8282}\u{70b9} ID");
            $table->unsignedBigInteger('parent_id')->nullable()->comment("\u{7236}\u{83dc}\u{5355} ID\uff0cnull=\u{4e00}\u{7ea7}");
            $table->string('name', 16)->comment("\u{83dc}\u{5355}\u{540d}\u{79f0}");
            $table->string('menu_type', 16)->comment("\u{83dc}\u{5355}\u{7c7b}\u{578b}\uff08none/view/click\uff09");
            $table->string('url', 255)->nullable()->comment("\u{8df3}\u{8f6c}\u{94fe}\u{63a5}\uff08view\uff09");
            $table->string('event_key', 128)->nullable()->comment("\u{70b9}\u{51fb} KEY\uff08click\uff09");
            $table->integer('sort_no')->default(0)->comment("\u{540c}\u{7ea7}\u{6392}\u{5e8f}");
            $table->boolean('enabled')->default(true)->comment("\u{662f}\u{5426}\u{542f}\u{7528}");
            $table->dateTime('synced_at')->nullable()->comment("\u{6700}\u{8fd1}\u{6210}\u{529f}\u{53d1}\u{5e03}\u{5230}\u{5fae}\u{4fe1}\u{65f6}\u{95f4}");
            $table->timestamps();

            $table->unique('node_key', 'uk_weixin_menu_node_key');
            $table->index(['parent_id', 'sort_no'], 'idx_weixin_menu_parent_sort');

            $table->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7}\u{81ea}\u{5b9a}\u{4e49}\u{83dc}\u{5355}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weixin_menu');
    }
};
