<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Configuration-driven loans. Additive: loans made from the old loan products keep working. */
    public function up(): void
    {
        Schema::create('loan_config_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('description', 500)->nullable();
            $table->enum('loan_type', ['individual', 'group']);
            $table->boolean('is_active')->default(true);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestamps();
        });
        Schema::create('repayment_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('description', 500)->nullable();
            $table->enum('frequency', ['weekly', 'monthly']);
            $table->unsignedSmallInteger('duration');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('repayment_plan_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repayment_plan_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedSmallInteger('from_period');
            $table->unsignedSmallInteger('to_period');
        });
        Schema::create('config_group_plan', function (Blueprint $table) {
            $table->foreignId('loan_config_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('repayment_plan_id')->constrained()->cascadeOnDelete();
            $table->primary(['loan_config_group_id', 'repayment_plan_id'], 'config_group_plan_pk');
        });
        Schema::create('loan_amount_ranges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_config_group_id')->constrained()->cascadeOnDelete();
            $table->decimal('min_amount', 14, 2);
            $table->decimal('max_amount', 14, 2);
            $table->boolean('is_active')->default(true);
        });
        // One method and one value per row, so the two methods can never be combined.
        Schema::create('stage_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_amount_range_id')->constrained()->cascadeOnDelete();
            $table->foreignId('repayment_plan_stage_id')->constrained()->cascadeOnDelete();
            $table->enum('method', ['fixed', 'percentage']);
            $table->decimal('value', 14, 4);
            $table->enum('basis', ['original', 'remaining'])->nullable();
            // fixed: installment | interest. percentage: installment | stage | tenure.
            $table->enum('applies', ['installment', 'interest', 'stage', 'tenure']);
            $table->unique(['loan_amount_range_id', 'repayment_plan_stage_id'], 'stage_rules_unique');
        });
        Schema::create('documentation_fees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_config_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('loan_amount_range_id')->nullable()->constrained()->cascadeOnDelete();
            $table->enum('method', ['fixed', 'percentage']);
            $table->decimal('value', 14, 4);
            $table->enum('basis', ['principal', 'total_repayment'])->nullable();
            $table->enum('collect', ['upfront', 'first_installment']);
            $table->boolean('is_enabled')->default(true);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
        });
        Schema::create('config_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_config_group_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->timestamp('created_at');
            $table->unique(['loan_config_group_id', 'version']);
        });
        Schema::create('group_loans', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_id')->index();
            $table->unsignedBigInteger('branch_id')->index();
            $table->unsignedBigInteger('loan_config_group_id');
            $table->unsignedBigInteger('repayment_plan_id');
            $table->decimal('amount_per_member', 14, 2);
            $table->date('loan_date');
            $table->string('purpose', 200);
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });
        Schema::create('loan_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('loan_id')->index();
            $table->decimal('amount', 14, 2);
            $table->date('paid_on');
            $table->unsignedBigInteger('received_by');
            $table->timestamps();
        });
        Schema::table('loans', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();
            $table->json('product_snapshot')->nullable()->change();
            $table->enum('interest_type', ['percentage', 'flat_amount'])->nullable()->change();
            $table->enum('installment_pattern', ['equal', 'stepped'])->nullable()->change();
            $table->unsignedBigInteger('loan_config_group_id')->nullable();
            $table->unsignedBigInteger('repayment_plan_id')->nullable();
            $table->unsignedInteger('config_version')->nullable();
            $table->json('config_snapshot')->nullable();
            $table->decimal('documentation_fee', 14, 2)->default(0);
            $table->unsignedBigInteger('group_loan_id')->nullable()->index();
        });
        Schema::table('loan_installments', function (Blueprint $table) {
            $table->string('stage_name', 80)->nullable();
            $table->decimal('fee_due', 14, 2)->default(0);
            $table->decimal('fee_paid', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('loan_installments', fn (Blueprint $table) => $table->dropColumn(['stage_name', 'fee_due', 'fee_paid']));
        Schema::table('loans', fn (Blueprint $table) => $table->dropColumn(['loan_config_group_id', 'repayment_plan_id', 'config_version', 'config_snapshot', 'documentation_fee', 'group_loan_id']));
        foreach (['loan_payments', 'group_loans', 'config_versions', 'documentation_fees', 'stage_rules', 'loan_amount_ranges', 'config_group_plan', 'repayment_plan_stages', 'repayment_plans', 'loan_config_groups'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
