<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repayment_plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('loan_type', ['individual', 'group', 'both']);
            $table->enum('frequency', ['weekly', 'fortnightly', 'monthly']);
            $table->decimal('min_amount', 14, 2);
            $table->decimal('max_amount', 14, 2);
            $table->enum('entry_mode', ['percentage', 'amount']);
            $table->decimal('reference_amount', 14, 2)->nullable();
            foreach (['interest_rate_min', 'interest_rate_default', 'interest_rate_max', 'fee_rate_min', 'fee_rate_default', 'fee_rate_max'] as $rate) {
                $table->decimal($rate, 7, 4);
            }
            $table->enum('fee_collect', ['deduct', 'upfront', 'first_installment']);
            $table->decimal('fee_round_to', 8, 2)->default(1);
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repayment_plans');
    }
};
