<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('loan_installment_id')->constrained()->restrictOnDelete();
            // Negative on a reversal.
            $table->decimal('principal', 14, 2)->default(0);
            $table->decimal('interest', 14, 2)->default(0);
            $table->decimal('fee', 14, 2)->default(0);
            $table->unique(['loan_payment_id', 'loan_installment_id'], 'allocations_payment_installment_unique');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_payment_allocations');
    }
};
