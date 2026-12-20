<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company contracts (platform DB). One company may have many contracts.
 * Comments use Unicode escapes so source stays ASCII-safe on Windows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_contracts', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->unsignedBigInteger('company_id')->comment("\u{4f01}\u{4e1a}ID\u{ff0c}\u{5bf9}\u{5e94} companies.id");
            $table->unsignedBigInteger('plan_id')->nullable()->comment("\u{5173}\u{8054}\u{5957}\u{9910}ID\u{ff08}\u{53ef}\u{7a7a}\u{ff1b}\u{903b}\u{8f91}\u{5bf9}\u{5e94} plans.id\u{ff0c}\u{8de8}\u{5e93}\u{65e0}\u{5916}\u{952e}\u{ff09}");
            $table->string('plan_name', 100)->nullable()->comment("\u{5957}\u{9910}\u{540d}\u{79f0}\u{5feb}\u{7167}");
            $table->string('contract_no', 64)->comment("\u{5408}\u{540c}\u{7f16}\u{53f7}");
            $table->string('status', 16)->default('draft')->comment("\u{5408}\u{540c}\u{72b6}\u{6001}\u{ff1a}draft\u{8349}\u{7a3f}/active\u{751f}\u{6548}/expired\u{5df2}\u{5230}\u{671f}");
            $table->string('payment_status', 16)->default('unpaid')->comment("\u{4ed8}\u{6b3e}\u{72b6}\u{6001}\u{ff1a}unpaid\u{672a}\u{4ed8}\u{6b3e}/partial\u{90e8}\u{5206}\u{4ed8}\u{6b3e}/paid\u{5df2}\u{4ed8}\u{6b3e}");
            $table->decimal('contract_amount', 12, 2)->nullable()->comment("\u{5408}\u{540c}\u{91d1}\u{989d}\u{ff08}\u{5143}\u{ff09}");
            $table->decimal('payment_amount', 12, 2)->nullable()->comment("\u{5df2}\u{4ed8}\u{91d1}\u{989d}\u{ff08}\u{5143}\u{ff09}");
            $table->date('plan_changed_at')->nullable()->comment("\u{66f4}\u{6362}\u{5957}\u{9910}\u{65e5}\u{671f}");
            $table->date('started_at')->nullable()->comment("\u{5408}\u{540c}\u{5f00}\u{59cb}\u{65e5}\u{671f}");
            $table->date('expires_at')->nullable()->comment("\u{5957}\u{9910}/\u{5408}\u{540c}\u{5230}\u{671f}\u{65e5}\u{671f}");
            $table->date('signed_at')->nullable()->comment("\u{7b7e}\u{7ea6}\u{65e5}\u{671f}");
            $table->date('planned_payment_at')->nullable()->comment("\u{8ba1}\u{5212}\u{4ed8}\u{6b3e}\u{65e5}\u{671f}");
            $table->date('payment_date')->nullable()->comment("\u{5b9e}\u{9645}\u{4ed8}\u{6b3e}\u{65e5}\u{671f}");
            $table->string('payment_method', 64)->nullable()->comment("\u{4ed8}\u{6b3e}\u{65b9}\u{5f0f}\u{ff08}\u{5982}\u{7ebf}\u{4e0b}\u{8f6c}\u{8d26}/\u{7ebf}\u{4e0a}\u{652f}\u{4ed8}/\u{5176}\u{4ed6}\u{ff09}");
            $table->unsignedBigInteger('contract_file_id')->nullable()->comment("\u{5408}\u{540c}\u{6587}\u{4ef6} OSS \u{6587}\u{4ef6} ID");
            $table->unsignedBigInteger('payment_voucher_file_id')->nullable()->comment("\u{4ed8}\u{6b3e}\u{51ed}\u{8bc1} OSS \u{6587}\u{4ef6} ID");
            $table->string('source', 32)->default('manual')->comment("\u{6765}\u{6e90}\u{ff1a}manual\u{4eba}\u{5de5}/plan_change_auto\u{6362}\u{5957}\u{9910}\u{81ea}\u{52a8}");
            $table->unsignedBigInteger('operator_user_id')->nullable()->comment("\u{64cd}\u{4f5c}\u{4eba}\u{5e73}\u{53f0}\u{7528}\u{6237}ID");
            $table->string('remark', 512)->nullable()->comment("\u{5907}\u{6ce8}");
            $table->timestamp('created_at')->nullable()->comment("\u{521b}\u{5efa}\u{65f6}\u{95f4}");
            $table->timestamp('updated_at')->nullable()->comment("\u{66f4}\u{65b0}\u{65f6}\u{95f4}");

            $table->unique(['contract_no'], 'uk_company_contracts_no');
            $table->index(['company_id'], 'idx_company_contracts_company');
            $table->index(['company_id', 'status'], 'idx_company_contracts_company_status');
            $table->index(['company_id', 'payment_status'], 'idx_company_contracts_company_pay');
            $table->index(['status'], 'idx_company_contracts_status');
            $table->index(['payment_status'], 'idx_company_contracts_payment');
            $table->index(['plan_id'], 'idx_company_contracts_plan');
            $table->index(['expires_at'], 'idx_company_contracts_expires');

            $table->comment("\u{4f01}\u{4e1a}\u{5408}\u{540c}\u{8868}\u{ff08}\u{5e73}\u{53f0}\u{5e93}\u{ff1b}\u{4e00}\u{4f01}\u{4e1a}\u{591a}\u{6761}\u{5408}\u{540c}\u{ff1b}\u{5ba2}\u{6237}\u{7ba1}\u{7406}/\u{5408}\u{540c}\u{6e05}\u{5355}\u{4f7f}\u{7528}\u{ff09}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_contracts');
    }
};
