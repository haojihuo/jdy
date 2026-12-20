<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company subscription change logs (platform DB). Comments use Unicode escapes for ASCII-safe source.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_subscription_change_logs', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->unsignedBigInteger('company_id')->comment("\u{4f01}\u{4e1a}ID\u{ff0c}\u{5bf9}\u{5e94} companies.id");
            $table->unsignedBigInteger('subscription_id')->nullable()->comment("\u{5173}\u{8054}\u{8ba2}\u{9605}ID\u{ff0c}\u{5bf9}\u{5e94} company_subscriptions.id\u{ff1b}\u{5f52}\u{6863}\u{540e}\u{53ef}\u{7a7a}");
            $table->string('action', 32)->comment("\u{52a8}\u{4f5c}\u{ff1a}assign\u{5f00}\u{901a}/change\u{66f4}\u{6362}/extend\u{5ef6}\u{671f}/shorten\u{7f29}\u{77ed}/freeze\u{51bb}\u{7ed3}/unfreeze\u{89e3}\u{51bb}/expire\u{8fc7}\u{671f}/cancel\u{53d6}\u{6d88}/migrate\u{8fc1}\u{79fb}");
            $table->unsignedBigInteger('from_plan_id')->nullable()->comment("\u{53d8}\u{66f4}\u{524d}\u{5957}\u{9910}ID");
            $table->unsignedBigInteger('to_plan_id')->nullable()->comment("\u{53d8}\u{66f4}\u{540e}\u{5957}\u{9910}ID");
            $table->dateTime('from_expires_at')->nullable()->comment("\u{53d8}\u{66f4}\u{524d}\u{5230}\u{671f}\u{65f6}\u{95f4}");
            $table->dateTime('to_expires_at')->nullable()->comment("\u{53d8}\u{66f4}\u{540e}\u{5230}\u{671f}\u{65f6}\u{95f4}");
            $table->string('from_status', 16)->nullable()->comment("\u{53d8}\u{66f4}\u{524d}\u{8ba2}\u{9605}\u{72b6}\u{6001}");
            $table->string('to_status', 16)->nullable()->comment("\u{53d8}\u{66f4}\u{540e}\u{8ba2}\u{9605}\u{72b6}\u{6001}");
            $table->unsignedBigInteger('operator_user_id')->nullable()->comment("\u{64cd}\u{4f5c}\u{4eba}\u{5e73}\u{53f0}\u{7528}\u{6237}ID\u{ff1b}\u{7cfb}\u{7edf}\u{4efb}\u{52a1}\u{53ef}\u{7a7a}");
            $table->string('remark', 512)->nullable()->comment("\u{53d8}\u{66f4}\u{8bf4}\u{660e}");
            $table->json('payload_json')->nullable()->comment("\u{6269}\u{5c55}\u{4e0a}\u{4e0b}\u{6587}\u{5feb}\u{7167}");
            $table->timestamp('created_at')->nullable()->comment("\u{8bb0}\u{5f55}\u{65f6}\u{95f4}");

            $table->index(['company_id', 'created_at'], 'idx_sub_change_logs_company_time');
            $table->index(['subscription_id'], 'idx_sub_change_logs_subscription');
            $table->index(['action'], 'idx_sub_change_logs_action');

            $table->comment("\u{4f01}\u{4e1a}\u{5957}\u{9910}\u{8ba2}\u{9605}\u{53d8}\u{66f4}\u{6d41}\u{6c34}\u{8868}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_subscription_change_logs');
    }
};
