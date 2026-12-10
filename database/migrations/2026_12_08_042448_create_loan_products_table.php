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
        Schema::create('loan_products', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name_en');
            $table->string('name_ta')->nullable();
            $table->enum('loan_type', ['group', 'individual']);
            $table->enum('interest_type', ['percentage', 'flat_amount']);
            $table->decimal('interest_rate', 9, 4)->nullable();
            $table->enum('installment_pattern', ['equal', 'stepped']);
            $table->enum('default_repayment_frequency', ['weekly', 'fortnightly', 'monthly'])->nullable();
            $table->smallInteger('default_first_due_after_days')->nullable();
            $table->smallInteger('default_tenure_periods')->nullable();
            $table->boolean('restrict_tenures')->default(false);
            $table->json('allowed_tenures')->nullable();
            $table->decimal('min_amount', 14, 2);
            $table->decimal('max_amount', 14, 2);
            $table->decimal('amount_step', 14, 2)->nullable();
            $table->decimal('rounding_unit', 6, 2)->default(1);
            $table->enum('rounding_mode', ['nearest', 'up', 'down'])->default('nearest');
            $table->boolean('requires_joint_liability')->default(true);
            $table->tinyInteger('min_co_signers')->default(1);
            $table->json('allowed_gender_policies')->nullable();
            $table->json('allowed_genders')->nullable();
            $table->json('required_signed_documents')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('loan_products');
    }
};
