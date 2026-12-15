<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loan_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('loan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('installment_no');
            $table->unsignedSmallInteger('stage_no');
            $table->date('due_date');
            foreach (['principal_due', 'interest_due', 'fee_due'] as $column) {
                $table->decimal($column, 14, 2);
            }
            foreach (['principal_paid', 'interest_paid', 'fee_paid'] as $column) {
                $table->decimal($column, 14, 2)->default(0);
            }
            $table->enum('status', ['due', 'partial', 'paid', 'waived'])->default('due');
            $table->date('settled_on')->nullable();
            $table->unique(['loan_id', 'installment_no']);
            $table->index(['due_date', 'status']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_installments');
    }
};
