<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company subscriptions (platform DB). Comments use Unicode escapes so source stays ASCII-safe on Windows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_subscriptions', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->unsignedBigInteger('company_id')->comment("\u{4f01}\u{4e1a}ID\u{ff0c}\u{5bf9}\u{5e94} companies.id");
            $table->unsignedBigInteger('plan_id')->comment("\u{5957}\u{9910}ID\u{ff0c}\u{903b}\u{8f91}\u{5bf9}\u{5e94} newcube_rules.plans.id\u{ff08}\u{8de8}\u{5e93}\u{65e0}\u{5916}\u{952e}\u{ff09}");
            $table->string('plan_code', 64)->nullable()->comment("\u{5957}\u{9910}\u{7f16}\u{7801}\u{5feb}\u{7167}\u{ff08}\u{4ec5}\u{5c55}\u{793a}\u{4e0e}\u{5ba1}\u{8ba1}\u{ff1b}\u{7edf}\u{8ba1}\u{4e0d}\u{4f9d}\u{8d56}\u{6b64}\u{5b57}\u{6bb5}\u{ff09}");
            $table->string('plan_name', 100)->nullable()->comment("\u{5957}\u{9910}\u{540d}\u{79f0}\u{5feb}\u{7167}\u{ff08}\u{4ec5}\u{5c55}\u{793a}\u{4e0e}\u{5ba1}\u{8ba1}\u{ff1b}Tab \u{6807}\u{9898}\u{4f18}\u{5148}\u{7528} plans \u{5b9e}\u{65f6}\u{540d}\u{79f0}\u{ff09}");
            $table->unsignedTinyInteger('is_current')->default(0)->comment("\u{662f}\u{5426}\u{5f53}\u{524d}\u{8ba2}\u{9605}\u{ff1a}0=\u{5426} 1=\u{662f}\u{ff08}\u{4e00}\u{4f01}\u{4e1a}\u{81f3}\u{591a}\u{4e00}\u{6761}\u{4e3a}1\uff0c\u{7531}\u{670d}\u{52a1}\u{5c42}\u{4fdd}\u{8bc1}\u{ff09}");
            $table->string('status', 16)->default('active')->comment("\u{8ba2}\u{9605}\u{72b6}\u{6001}\u{ff1a}active\u{751f}\u{6548}\u{4e2d}/grace\u{5bbd}\u{9650}\u{671f}/expired\u{5df2}\u{8fc7}\u{671f}/frozen\u{5df2}\u{51bb}\u{7ed3}/cancelled\u{5df2}\u{53d6}\u{6d88}/superseded\u{5df2}\u{88ab}\u{66ff}\u{6362}");
            $table->string('source', 32)->default('manual')->comment("\u{6765}\u{6e90}\u{ff1a}register_default\u{6ce8}\u{518c}\u{9ed8}\u{8ba4}/cert_upgrade\u{8ba4}\u{8bc1}\u{5347}\u{6863}/manual_assign\u{4eba}\u{5de5}\u{5206}\u{914d}/manual_change\u{4eba}\u{5de5}\u{66f4}\u{6362}/system_migrate\u{7cfb}\u{7edf}\u{8fc1}\u{79fb}");
            $table->dateTime('started_at')->comment("\u{8ba2}\u{9605}\u{751f}\u{6548}\u{5f00}\u{59cb}\u{65f6}\u{95f4}");
            $table->dateTime('expires_at')->nullable()->comment("\u{5230}\u{671f}\u{65f6}\u{95f4}\u{ff1b}NULL\u{8868}\u{793a}\u{4e0d}\u{9650}\u{671f}");
            $table->dateTime('grace_ends_at')->nullable()->comment("\u{5bbd}\u{9650}\u{622a}\u{6b62}\u{65f6}\u{95f4}");
            $table->integer('default_days_snapshot')->default(0)->comment("\u{5f00}\u{901a}\u{65f6}\u{5957}\u{9910}\u{9ed8}\u{8ba4}\u{4f7f}\u{7528}\u{5929}\u{6570}\u{5feb}\u{7167}");
            $table->integer('grace_days_snapshot')->default(0)->comment("\u{5f00}\u{901a}\u{65f6}\u{5957}\u{9910}\u{5bbd}\u{9650}\u{5929}\u{6570}\u{5feb}\u{7167}");
            $table->string('charge_mode_snapshot', 16)->nullable()->comment("\u{5f00}\u{901a}\u{65f6}\u{5957}\u{9910}\u{6027}\u{8d28}\u{5feb}\u{7167}\u{ff1a}free\u{514d}\u{8d39}/paid\u{6536}\u{8d39}");
            $table->unsignedBigInteger('operator_user_id')->nullable()->comment("\u{6700}\u{8fd1}\u{64cd}\u{4f5c}\u{4eba}\u{5e73}\u{53f0}\u{7528}\u{6237}ID\u{ff1b}\u{7cfb}\u{7edf}\u{81ea}\u{52a8}\u{53ef}\u{7a7a}");
            $table->string('remark', 512)->nullable()->comment("\u{5907}\u{6ce8}");
            $table->timestamp('created_at')->nullable()->comment("\u{521b}\u{5efa}\u{65f6}\u{95f4}");
            $table->timestamp('updated_at')->nullable()->comment("\u{66f4}\u{65b0}\u{65f6}\u{95f4}");

            $table->index(['company_id'], 'idx_company_subscriptions_company');
            $table->index(['plan_id'], 'idx_company_subscriptions_plan');
            $table->index(['plan_id', 'is_current'], 'idx_company_subscriptions_plan_current');
            $table->index(['company_id', 'is_current'], 'idx_company_subscriptions_company_current');
            $table->index(['status'], 'idx_company_subscriptions_status');
            $table->index(['expires_at'], 'idx_company_subscriptions_expires');

            $table->comment("\u{4f01}\u{4e1a}\u{5957}\u{9910}\u{8ba2}\u{9605}\u{5b9e}\u{4f8b}\u{8868}\u{ff1b}\u{5ba2}\u{6237}\u{7ba1}\u{7406}\u{6309} plan_id \u{7edf}\u{8ba1}\u{4f01}\u{4e1a}\u{6570}\u{ff1b}\u{73a9}\u{6cd5}\u{53d8}\u{66f4}\u{53ef}\u{6574}\u{8868}\u{5e9f}\u{5f03}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_subscriptions');
    }
};
