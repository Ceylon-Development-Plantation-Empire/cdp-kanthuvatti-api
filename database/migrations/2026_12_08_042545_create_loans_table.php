<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('loans', function (Blueprint $table) {
            $table->id();
            $table->string('loan_no')->unique();
            $table->unsignedBigInteger('member_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('group_id')->nullable();
            $table->unsignedBigInteger('centre_id')->nullable();
            $table->smallInteger('cycle_no')->default(1);
            $table->json('product_snapshot');
            $table->decimal('principal', 14, 2);
            $table->enum('interest_type', ['percentage', 'flat_amount']);
            $table->decimal('interest_rate', 9, 4)->nullable();
            $table->enum('installment_pattern', ['equal', 'stepped']);
            $table->enum('repayment_frequency', ['weekly', 'fortnightly', 'monthly'])->nullable();
            $table->smallInteger('repayment_weekday')->nullable();
            $table->smallInteger('repayment_month_day')->nullable();
            $table->date('first_due_override_on')->nullable();
            $table->decimal('total_interest', 14, 2);
            $table->decimal('total_payable', 14, 2);
            $table->decimal('total_fees', 14, 2)->default(0);
            $table->string('purpose_category')->nullable();
            $table->text('purpose_text')->nullable();
            $table->date('applied_on');
            $table->date('approved_on')->nullable();
            $table->date('disbursed_on')->nullable();
            $table->date('first_due_on')->nullable();
            $table->date('maturity_on')->nullable();
            $table->date('closed_on')->nullable();
            $table->enum('status', ['draft', 'submitted', 'awaiting_signed_copies', 'in_approval', 'approved', 'disbursed', 'closed', 'rejected', 'cancelled', 'written_off']);
            $table->tinyInteger('active_key')->nullable()->storedAs("IF(status IN ('closed','rejected','cancelled'), NULL, 1)");
            $table->smallInteger('credit_score_at_application')->nullable();
            $table->json('custom_fields')->nullable();
            $table->timestamps();
            $table->unique(['member_id', 'active_key'], 'loans_member_active_unique');
            $table->index('branch_id');
            $table->index('group_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('loans');
    }
};
